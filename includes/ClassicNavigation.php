<?php

declare(strict_types=1);

namespace EtchWpMcp;

use InvalidArgumentException;
use WP_Error;

/** Fixed native WordPress classic menu resources for the navigation ability pair. */
final class ClassicNavigation
{
    private const ROUTES = ['classic-menus' => '/wp/v2/menus', 'classic-items' => '/wp/v2/menu-items'];
    private const FIELDS = [
        'classic-menus' => ['name', 'slug', 'description', 'locations', 'auto_add'],
        'classic-items' => ['title', 'type', 'object', 'object_id', 'parent', 'menu_order', 'url', 'target', 'attr_title', 'description', 'classes', 'xfn', 'menus', 'status'],
    ];

    private static function route(string $kind): string
    {
        $object = $kind === 'classic-menus' ? get_taxonomy('nav_menu') : get_post_type_object('nav_menu_item');
        if (!isset(self::ROUTES[$kind]) || !$object) {
            throw new InvalidArgumentException('Native classic navigation registry is unavailable.');
        }
        return '/' . ($object->rest_namespace ?: 'wp/v2') . '/' . ($object->rest_base ?: basename(self::ROUTES[$kind]));
    }

    private static function owned(string $kind, string $route, string $method): object
    {
        $object = $kind === 'classic-menus' ? get_taxonomy('nav_menu') : get_post_type_object('nav_menu_item');
        $controller = $object ? $object->get_rest_controller() : null;
        if (!$controller) {
            throw new InvalidArgumentException('Native classic navigation REST controller is unavailable.');
        }
        NativeResource::verifyController($route, $method, $controller);
        return $controller;
    }

    private static function config(): array
    {
        wp_cache_delete('nav_menu_options', 'options');
        wp_cache_delete('theme_mods_' . get_stylesheet(), 'options');
        wp_cache_delete('alloptions', 'options');
        $options = get_option('nav_menu_options', []);
        $config = ['theme' => get_stylesheet(), 'locations' => get_nav_menu_locations(), 'auto_add' => is_array($options) ? ($options['auto_add'] ?? []) : []];
        if (strlen(wp_json_encode($config)) > 1048576) {
            throw new InvalidArgumentException('Classic navigation configuration exceeds the 1 MiB recovery bound.');
        }
        return $config;
    }

    private static function one(string $kind, int $id): ?array
    {
        self::owned($kind, self::route($kind), 'GET');
        NativeResource::prepare('GET', self::route($kind));
        if (!$id) {
            return null;
        }
        if ($kind === 'classic-items') {
            clean_post_cache($id);
        } else {
            clean_term_cache($id, 'nav_menu');
        }
        $object = $kind === 'classic-menus' ? wp_get_nav_menu_object($id) : get_post($id);
        if (!$object || $kind === 'classic-items' && $object->post_type !== 'nav_menu_item') {
            return null;
        }
        self::owned($kind, self::route($kind) . '/' . $id, 'GET');
        return NativeResource::request('GET', self::route($kind) . '/' . $id, ['context' => 'edit']);
    }

    private static function stamp(string $kind, int $id, ?array $record, array $config): array
    {
        return ['kind' => $kind, 'id' => $id, 'document' => $record, 'stored_title' => $kind === 'classic-items' && $record ? get_post($id)->post_title : null, 'config' => $config];
    }

    public static function inspect(array $input): array|WP_Error
    {
        try {
            $config = self::config();
            if ($input['kind'] === 'locations') {
                return NativeResource::document(['registered' => get_registered_nav_menus(), 'assignments' => $config['locations'], 'auto_add' => $config['auto_add']], $input);
            }
            $kind = $input['kind'];
            if (!isset(self::ROUTES[$kind])) {
                throw new InvalidArgumentException('Choose a documented native classic navigation kind.');
            }
            if (($input['mode'] ?? '') === 'schema') {
                $controller = self::owned($kind, self::route($kind), 'GET');
                $native = $controller->get_public_item_schema();
                $schema = ['kind' => $kind, 'fields' => array_intersect_key($native['properties'], array_flip(self::FIELDS[$kind])),
                    'actions' => $kind === 'classic-menus' ? ['create', 'update', 'delete', 'restore'] : ['create', 'update', 'trash', 'restore'],
                    'revision' => 'Inspect an individual ID before existing-record mutation. List revision is for creation configuration.',
                    'recovery' => 'Item trash/restore preserves IDs. Empty-menu deletion requires reference migration; recreation reports new IDs.',
                    'ordering' => 'Native positive positions are supported; unrelated updates preserve legacy stored zero ordering.'];
                if (isset($input['expected_revision'])) {
                    NativeResource::expect($schema, $input);
                }
                return NativeResource::document($schema, array_replace($input, ['mode' => 'document']));
            }
            if (!in_array($input['mode'] ?? 'document', ['document', 'raw'], true)) {
                throw new InvalidArgumentException('Classic inspection modes are document, raw and schema.');
            }
            $id = $input['id'] ?? 0;
            $record = self::one($kind, $id);
            $stamp = self::stamp($kind, $id, $record, $config);
            if (isset($input['expected_revision'])) {
                NativeResource::expect($stamp, $input);
            }
            $revision = NativeResource::revision($stamp);
            if ($id) {
                if (!$record) {
                    return ['id' => $id, 'missing' => true, 'revision' => $revision];
                }
                $result = NativeResource::document($record, $input);
                $result['revision'] = $revision;
                $result['stored_title'] = $stamp['stored_title'];
                return $result;
            }
            $query = ['orderby' => 'id', 'order' => 'asc'];
            if ($kind === 'classic-items') {
                $query['status'] = ['publish', 'draft', 'private', 'pending', 'future', 'trash'];
                if (isset($input['menu'])) {
                    $query['menus'] = [$input['menu']];
                }
            }
            $result = NativeResource::collection(self::route($kind), $input, $query);
            $revisions = [];
            foreach ($result['items'] as $item) {
                $revisions[$item['id']] = NativeResource::revision(self::stamp($kind, $item['id'], $item, $config));
            }
            return $result + ['revision' => $revision, 'revision_scope' => 'Creation configuration. Existing mutations use an individual resource revision.', 'resource_revisions' => $revisions];
        } catch (\Throwable $error) {
            return NativeResource::failure($error, null, false);
        }
    }

    private static function fields(string $kind, array $fields, int $id): void
    {
        $allowed = self::FIELDS[$kind];
        if (array_diff(array_keys($fields), $allowed) || strlen(wp_json_encode($fields)) > 65536) {
            throw new InvalidArgumentException('Use documented bounded native classic navigation fields.');
        }
        if ($kind === 'classic-menus') {
            foreach (['name', 'description'] as $key) {
                if (isset($fields[$key]) && (!is_string($fields[$key]) || strlen($fields[$key]) > 2000 || sanitize_text_field($fields[$key]) !== $fields[$key])) {
                    throw new InvalidArgumentException('Menu labels must be bounded plain text.');
                }
            }
            if (isset($fields['slug']) && (!is_string($fields['slug']) || strlen($fields['slug']) > 200 || sanitize_title($fields['slug']) !== $fields['slug'])) {
                throw new InvalidArgumentException('Use a native canonical menu slug.');
            }
            return;
        }
        foreach (['object_id', 'parent', 'menu_order', 'menus'] as $key) {
            if (isset($fields[$key]) && (!is_int($fields[$key]) || $fields[$key] < 0)) {
                throw new InvalidArgumentException('Classic menu identifiers/order require nonnegative integers.');
            }
        }
        foreach (['description', 'attr_title'] as $key) {
            if (isset($fields[$key]) && (!is_string($fields[$key]) || strlen($fields[$key]) > 4000 || wp_kses_post($fields[$key]) !== $fields[$key])) {
                throw new InvalidArgumentException('Classic menu descriptions require bounded safe content.');
            }
        }
        if (isset($fields['title']) && (!is_string($fields['title']) || strlen($fields['title']) > 200 || wp_kses_post($fields['title']) !== $fields['title'])) {
            throw new InvalidArgumentException('Menu item title must be bounded plain text.');
        }
        $type = $fields['type'] ?? 'custom';
        if ($type === 'post_type') {
            $post = get_post($fields['object_id'] ?? 0);
            if (!$post || ($fields['object'] ?? '') !== $post->post_type || !current_user_can('read_post', $post->ID)) {
                throw new InvalidArgumentException('Classic content links require a readable WordPress target.');
            }
            if (($post->post_status !== 'publish' || $post->post_password !== '') && empty($fields['title'])) {
                throw new InvalidArgumentException('Supply an explicit label when linking content whose title is not public.');
            }
        } elseif ($type === 'taxonomy') {
            $term = get_term($fields['object_id'] ?? 0);
            if (!$term || is_wp_error($term) || $term->taxonomy !== ($fields['object'] ?? '') || !get_taxonomy($term->taxonomy)?->public) {
                throw new InvalidArgumentException('Classic taxonomy links require public terms.');
            }
        } elseif ($type === 'post_type_archive') {
            $object = get_post_type_object($fields['object'] ?? '');
            if (!$object || !$object->public || !$object->has_archive) {
                throw new InvalidArgumentException('Classic archive links require a public native archive.');
            }
        } elseif ($type !== 'custom') {
            throw new InvalidArgumentException('Unsupported native classic menu item type.');
        }
        if (isset($fields['url'])) {
            NavigationAbilities::attributes('core/navigation-link', ['label' => 'Menu link', 'url' => $fields['url']]);
        }
        $menu = isset($fields['menus']) ? wp_get_nav_menu_object($fields['menus']) : null;
        if (!$menu || is_wp_error($menu)) {
            throw new InvalidArgumentException('Menu items require an existing native menu ID.');
        }
        $parent = $fields['parent'] ?? 0;
        $seen = [$id];
        for ($depth = 0; $parent; ++$depth) {
            $post = get_post($parent);
            $menus = wp_get_object_terms($parent, 'nav_menu', ['fields' => 'ids']);
            if ($depth > 8 || in_array($parent, $seen, true) || !$post || $post->post_type !== 'nav_menu_item' || $post->post_status === 'trash' || is_wp_error($menus) || !in_array((int) $menu->term_id, $menus, true)) {
                throw new InvalidArgumentException('Menu parent must be in the same menu without cycles or excessive depth.');
            }
            $seen[] = $parent;
            $parent = (int) get_post_meta($parent, '_menu_item_menu_item_parent', true);
        }
    }

    private static function editable(string $kind, array $record, ?string $storedTitle = null): array
    {
        $keys = self::FIELDS[$kind];
        $fields = array_intersect_key($record, array_flip($keys));
        if ($kind === 'classic-items') {
            $fields['title'] = $storedTitle ?? (get_post($record['id'])->post_title ?? $record['title']['raw'] ?? '');
        }
        return $fields;
    }

    private static function legacyBlocks(array $blocks, int $id, int $depth = 0): void
    {
        if ($depth > 32) {
            throw new InvalidArgumentException('Legacy-widget reference nesting exceeds its budget.');
        }
        foreach ($blocks as $block) {
            $attrs = $block['attrs'] ?? [];
            if (($block['blockName'] ?? '') === 'core/legacy-widget' && ($attrs['idBase'] ?? '') === 'nav_menu') {
                $encoded = $attrs['instance']['encoded'] ?? null;
                $hash = $attrs['instance']['hash'] ?? null;
                if (is_string($encoded) && is_string($hash)) {
                    $serialized = base64_decode($encoded, true);
                    if (is_string($serialized) && hash_equals(wp_hash($serialized), $hash)) {
                        $instance = @unserialize($serialized, ['allowed_classes' => false]);
                        if (is_array($instance) && (int) ($instance['nav_menu'] ?? 0) === $id) {
                            throw new InvalidArgumentException('A native legacy-widget block references this menu. Migrate it before deletion.');
                        }
                    }
                }
            }
            self::legacyBlocks($block['innerBlocks'] ?? [], $id, $depth + 1);
        }
    }

    private static function legacyReferences(int $id): void
    {
        global $wpdb;
        $last = 0;
        $count = 0;
        $bytes = 0;
        do {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded raw content scan includes unpublished consumers before deletion.
            $posts = $wpdb->get_results($wpdb->prepare("SELECT ID, post_content FROM {$wpdb->posts} WHERE ID>%d AND post_type <> 'revision' ORDER BY ID LIMIT 100", $last));
            if ($wpdb->last_error) {
                throw new InvalidArgumentException('Legacy-widget content reference scan failed.');
            }
            foreach ($posts as $post) {
                $last = (int) $post->ID;
                if (++$count > 10000 || ($bytes += strlen($post->post_content)) > 16777216) {
                    throw new InvalidArgumentException('Legacy-widget reference scan exceeds 10000 records or 16 MiB.');
                }
                self::legacyBlocks(parse_blocks($post->post_content), $id);
            }
        } while (count($posts) === 100);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Size-limited raw block-widget option read for reference safety.
        $raw = $wpdb->get_var("SELECT CASE WHEN LENGTH(option_value)>1048576 THEN NULL ELSE option_value END FROM {$wpdb->options} WHERE option_name='widget_block'");
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Distinguish missing widget option from oversized value.
        if ($wpdb->last_error || $raw === null && $wpdb->get_var("SELECT option_id FROM {$wpdb->options} WHERE option_name='widget_block'")) {
            throw new InvalidArgumentException('Native block-widget references cannot be verified within 1 MiB.');
        }
        $widgets = is_string($raw) && is_serialized($raw) ? @unserialize($raw, ['allowed_classes' => false]) : [];
        if (!is_array($widgets)) {
            throw new InvalidArgumentException('Native block-widget storage contract cannot be verified.');
        }
        foreach ($widgets as $widget) {
            if (is_array($widget) && isset($widget['content']) && is_string($widget['content'])) {
                self::legacyBlocks(parse_blocks($widget['content']), $id);
            }
        }
    }

    private static function unusedMenu(int $id): void
    {
        global $wpdb;
        self::legacyReferences($id);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check current menu-item relationships before menu deletion.
        $linked = $wpdb->get_var($wpdb->prepare("SELECT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->term_relationships} r ON p.ID=r.object_id JOIN {$wpdb->term_taxonomy} t ON r.term_taxonomy_id=t.term_taxonomy_id WHERE p.post_type='nav_menu_item' AND t.taxonomy='nav_menu' AND t.term_id=%d LIMIT 1", $id));
        $options = get_option('nav_menu_options', []);
        if (in_array($id, array_map('intval', $options['auto_add'] ?? []), true)) {
            throw new InvalidArgumentException('Disable native automatic page addition before deleting this menu.');
        }
        if ($wpdb->last_error || $linked || in_array($id, array_map('intval', get_nav_menu_locations()), true)) {
            throw new InvalidArgumentException('Menu has native items or a theme location. Migrate references before deletion.');
        }
        wp_cache_delete('widget_nav_menu', 'options');
        wp_cache_delete('alloptions', 'options');
        foreach (get_option('widget_nav_menu', []) as $widget) {
            if (is_array($widget) && (int) ($widget['nav_menu'] ?? 0) === $id) {
                throw new InvalidArgumentException('A native navigation widget references this menu.');
            }
        }
        $last = 0;
        $count = 0;
        $bytes = 0;
        do {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded scan of all theme location assignments, including inactive themes.
            $rows = $wpdb->get_results($wpdb->prepare("SELECT option_id, CASE WHEN LENGTH(option_value)>1048576 THEN NULL ELSE option_value END AS raw_value FROM {$wpdb->options} WHERE option_id>%d AND option_name LIKE %s ORDER BY option_id LIMIT 10", $last, $wpdb->esc_like('theme_mods_') . '%'));
            if ($wpdb->last_error) {
                throw new InvalidArgumentException('Theme location reference scan failed.');
            }
            foreach ($rows as $row) {
                $last = (int) $row->option_id;
                if ($row->raw_value === null || ++$count > 1000 || ($bytes += strlen($row->raw_value)) > 16777216) {
                    throw new InvalidArgumentException('Theme location scan exceeds its bounded recovery/reference scope.');
                }
                $mods = is_serialized($row->raw_value) ? @unserialize($row->raw_value, ['allowed_classes' => false]) : null;
                $locations = is_array($mods) ? ($mods['nav_menu_locations'] ?? []) : [];
                if (!is_array($locations)) {
                    throw new InvalidArgumentException('A stored theme location contract cannot be verified.');
                }
                foreach ($locations as $menuId) {
                    if ((int) $menuId === $id) {
                        throw new InvalidArgumentException('A stored theme location references this menu, possibly in an inactive theme.');
                    }
                }
            }
        } while (count($rows) === 10);
    }

    private static function unusedItem(int $id): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check current child relationships before deleting menu item.
        $child = $wpdb->get_var($wpdb->prepare("SELECT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON p.ID=m.post_id WHERE p.post_type='nav_menu_item' AND m.meta_key='_menu_item_menu_item_parent' AND m.meta_value=%s LIMIT 1", (string) $id));
        if ($wpdb->last_error || $child) {
            throw new InvalidArgumentException('Menu item has children. Move them before trashing.');
        }
    }

    public static function manage(array $input): array|WP_Error
    {
        $snapshot = null;
        $dispatched = false;
        $created = 0;
        try {
            $kind = $input['kind'];
            $action = $input['action'] ?? '';

            if (empty($input['acknowledge_global_effect']) || !isset(self::ROUTES[$kind]) || !in_array($action, ['create', 'update', 'delete', 'trash', 'restore'], true)) {
                throw new InvalidArgumentException('Choose native classic menu/item lifecycle and acknowledge global effects. Assign locations through classic-menus fields.locations.');
            }
            $id = $input['id'] ?? 0;
            $config = self::config();
            if ($action === 'create' && $id) {
                throw new InvalidArgumentException('Creation does not accept an existing ID. ');
            }
            $before = self::one($kind, $id);
            NativeResource::expect(self::stamp($kind, $id, $before, $config), $input);
            if ($action !== 'create' && !$before && $action !== 'restore') {
                throw new InvalidArgumentException('Classic navigation record does not exist.');
            }
            $fields = $input['fields'] ?? [];
            if ($action === 'restore') {
                $saved = NativeResource::restore('classic_navigation', $input['snapshot_id'] ?? '', $kind . ':' . $id);
                if (($saved['theme'] ?? '') !== get_stylesheet()) {
                    throw new InvalidArgumentException('Theme changed since the recovery snapshot. Reconcile locations explicitly.');
                }
                $fields = self::editable($kind, $saved['record'], $saved['stored_title'] ?? null);
                if ($kind === 'classic-menus') {
                    foreach ($saved['locations'] as $menuId) {
                        if ($menuId && !wp_get_nav_menu_object($menuId)) {
                            throw new InvalidArgumentException('A previous location target is missing. Reconcile it before restoring.');
                        }
                    }
                }
            } elseif ($before) {
                $fields = array_replace(self::editable($kind, $before), $fields);
            }
            if ($kind === 'classic-menus' && $action === 'trash') {
                throw new InvalidArgumentException('Native classic menus have no trash. Explicit delete is restricted to empty, unassigned, unreferenced menus.');
            }
            $remove = in_array($action, ['delete', 'trash'], true);
            if ($kind === 'classic-menus' && $remove) {
                self::unusedMenu($id);
            }
            if ($kind === 'classic-items' && $remove) {
                if (!EMPTY_TRASH_DAYS) {
                    throw new InvalidArgumentException('Native item trash is disabled; permanent item deletion is refused.');
                }
                self::unusedItem($id);
            }
            if (!$remove) {
                self::fields($kind, $fields, $action === 'create' ? 0 : $id);
            }
            $create = $action === 'create' || $action === 'restore' && !$before;
            if ($kind === 'classic-items' && $create && ($fields['type'] ?? 'custom') === 'custom') {
                unset($fields['object_id']);
            }
            $preserveZero = $kind === 'classic-items' && !$create && !$remove && ($fields['menu_order'] ?? 1) === 0 && ($action === 'restore' || !array_key_exists('menu_order', $input['fields'] ?? []));
            if ($preserveZero && !current_user_can('edit_post', $id)) {
                throw new InvalidArgumentException('Native item ordering preservation requires object edit permission.');
            }
            $route = self::route($kind) . ($create ? '' : '/' . $id);
            $method = $remove ? 'DELETE' : 'POST';
            $payload = $remove ? ['force' => $kind === 'classic-menus'] : $fields;
            if ($preserveZero) {
                unset($payload['menu_order']);
            }
            self::owned($kind, $route, $method);
            NativeResource::prepare($method, $route, $payload);
            if (!empty($input['dry_run'])) {
                return ['changed' => false, 'dry_run' => true, 'revision' => NativeResource::revision(self::stamp($kind, $id, $before, $config))];
            }
            $snapshot = NativeResource::snapshot('classic_navigation', $kind . ':' . $id, ['record' => $before ?? [], 'stored_title' => $kind === 'classic-items' && $before ? get_post($id)->post_title : null, 'locations' => $config['locations'], 'theme' => $config['theme']]);
            NativeResource::expect(self::stamp($kind, $id, self::one($kind, $id), self::config()), $input);
            if ($remove) {
                if ($kind === 'classic-menus') {
                    self::unusedMenu($id);
                } else {
                    self::unusedItem($id);
                }
            }
            $dispatched = true;
            if ($kind === 'classic-items' && $remove) {
                MutationGuard::check();
                if (!current_user_can('delete_post', $id) || !wp_trash_post($id)) {
                    throw new InvalidArgumentException('Native menu item trash failed.');
                }
                $result = ['id' => $id];
            } else {
                if ($kind === 'classic-items' && $action === 'restore' && ($before['status'] ?? '') === 'trash') {
                    $status = $fields['status'] ?? 'draft';
                    $restoreStatus = static fn($native, $postId): string => $postId === $id ? $status : $native;
                    add_filter('wp_untrash_post_status', $restoreStatus, 10, 2);
                    try {
                        MutationGuard::check();
                        if (!current_user_can('delete_post', $id) || !wp_untrash_post($id)) {
                            throw new InvalidArgumentException('Native menu item restore failed.');
                        }
                    } finally {
                        remove_filter('wp_untrash_post_status', $restoreStatus, 10);
                    }
                }
                $result = NativeResource::request($method, $route, $payload);
            }
            $created = $create ? ($result['id'] ?? 0) : $id;
            if ($preserveZero) {
                MutationGuard::check();
                $ordered = wp_update_post(['ID' => $created, 'menu_order' => 0], true);
                if (is_wp_error($ordered) || !$ordered) {
                    throw new InvalidArgumentException('Native legacy zero-order preservation failed.');
                }
            }
            if ($action === 'restore' && $kind === 'classic-menus') {
                foreach ($saved['locations'] as $location => $menuId) {
                    if ($menuId && !wp_get_nav_menu_object($menuId)) {
                        throw new InvalidArgumentException('A previous location target no longer exists. Reconcile locations explicitly.');
                    }
                }
                MutationGuard::check();
                set_theme_mod('nav_menu_locations', $saved['locations']);
                if (get_nav_menu_locations() !== $saved['locations']) {
                    throw new InvalidArgumentException('Native theme location recovery could not be verified.');
                }
            }
            $after = self::one($kind, $created);
            $actual = $after ? [$created => $after] : [];
            if ($remove) {
                if ($kind === 'classic-menus' ? isset($actual[$id]) : ($actual[$id]['status'] ?? '') !== 'trash') {
                    throw new InvalidArgumentException('Native navigation removal could not be verified.');
                }
            } elseif (!$created || !isset($actual[$created])) {
                throw new InvalidArgumentException('Native navigation persistence could not be verified.');
            }
            if (!$remove) {
                $actualFields = self::editable($kind, $actual[$created]);
                foreach ($fields as $key => $value) {
                    if ($key === 'menu_order' && $value === 0 && !$preserveZero || $key === 'url' && ($fields['type'] ?? '') !== 'custom') {
                        continue;
                    }
                    $stored = $actualFields[$key] ?? null;
                    if ($key === 'locations' && is_array($stored)) {
                        sort($value);
                        sort($stored);
                    }
                    if ($stored !== $value) {
                        throw new InvalidArgumentException('Native classic navigation transformed field ' . $key . '. Inspect before retrying.');
                    }
                }
            }
            return ['changed' => true, 'id' => $created, 'revision' => NativeResource::revision(self::stamp($kind, $created, $after, self::config())), 'snapshot_id' => $snapshot, 'reconcile_id' => $action === 'restore' && $created !== $id, 'concurrency' => 'Native menu/location writes and hooks can partially persist; inspect before retrying.'];
        } catch (\Throwable $error) {
            $failure = NativeResource::failure($error, $snapshot, $dispatched);
            $failure->add_data($failure->get_error_data() + ['created_id' => $created]);
            return $failure;
        }
    }
}
