<?php

declare(strict_types=1);

namespace EtchWpMcp;

use InvalidArgumentException;
use WP_Error;

/** Authenticated native term administration when the taxonomy has no REST collection. */
final class NativeTerms
{
    private static function taxonomy(array $input): object
    {
        $name = $input['taxonomy'] ?? '';
        $object = get_taxonomy($name);
        if (!$object || $object->show_in_rest || !ContentAbilities::supportsType($name, true)) {
            throw new InvalidArgumentException('Choose a registered non-REST taxonomy.');
        }
        return $object;
    }

    private static function state(array $input): array
    {
        $object = self::taxonomy($input);
        $id = (int) ($input['id'] ?? 0);
        clean_term_cache($id, $object->name);
        wp_cache_delete($id, 'term_meta');
        if (!current_user_can('edit_term', $id)) {
            throw new InvalidArgumentException('Native object-level term permission denied.');
        }
        $term = get_term($id, $object->name, ARRAY_A, 'raw');
        if (is_wp_error($term) || !$term) {
            throw new InvalidArgumentException('Native taxonomy term not found.');
        }
        return ['document' => ['id' => $id] + array_intersect_key($term, array_flip(['term_id', 'name', 'slug', 'taxonomy', 'description', 'parent', 'count', 'term_group'])), 'metadata_fingerprint' => hash_hmac('sha256', maybe_serialize(get_term_meta($id)), wp_salt('auth'))];
    }

    public static function inspect(array $input): array|WP_Error
    {
        try {
            $object = self::taxonomy($input);
            if (isset($input['id'])) {
                $state = self::state($input);
                if (isset($input['expected_revision'])) {
                    NativeResource::expect($state, $input);
                }
                if (($input['mode'] ?? '') === 'raw') {
                    return NativeResource::document($state, $input);
                }
                return $state + ['revision' => NativeResource::revision($state), 'persistence' => 'Native WordPress taxonomy APIs; no anonymous REST collection is enabled.'];
            }
            if (!current_user_can($object->cap->manage_terms)) {
                throw new InvalidArgumentException('WordPress denied edit-context listing for this taxonomy.');
            }
            $args = ['taxonomy' => $object->name, 'hide_empty' => false, 'search' => $input['search'] ?? ''];
            $items = get_terms($args + ['number' => 21, 'offset' => (($input['page'] ?? 1) - 1) * 20]);
            $total = wp_count_terms($args);
            if (is_wp_error($items) || is_wp_error($total)) {
                throw new InvalidArgumentException('Native term listing failed.');
            }
            $documents = array_map(static fn($term): array => ['id' => $term->term_id, 'name' => $term->name, 'slug' => $term->slug, 'taxonomy' => $term->taxonomy, 'description' => $term->description, 'parent' => $term->parent, 'count' => $term->count], array_slice($items, 0, 20));
            if (strlen(wp_json_encode($documents)) > 131072) {
                throw new InvalidArgumentException('Term listing exceeds 128 KiB; inspect individual terms.');
            }
            return ['items' => $documents, 'total' => (int) $total, 'page' => $input['page'] ?? 1, 'per_page' => 20, 'has_more' => count($items) > 20];
        } catch (\Throwable $error) {
            return NativeResource::failure($error, null, false);
        }
    }

    public static function manage(array $input): array|WP_Error
    {
        $snapshot = null;
        $dispatched = false;
        $id = (int) ($input['id'] ?? 0);
        try {
            $object = self::taxonomy($input);
            $action = $input['action'] ?? '';
            if (!in_array($action, ['create', 'update'], true)) {
                throw new InvalidArgumentException('Non-REST terms support native create/update and snapshot recovery; irreversible deletion is not exposed.');
            }
            if ($action === 'create' ? (!current_user_can($object->cap->manage_terms) || !current_user_can($object->cap->edit_terms)) : !current_user_can('edit_term', $id)) {
                throw new InvalidArgumentException('Native term mutation permission denied.');
            }
            $before = $action === 'create' ? null : self::state($input);
            if ($before !== null) {
                NativeResource::expect($before, $input);
            }
            $fields = $input['fields'] ?? [];
            if (isset($input['snapshot_id'])) {
                if ($action !== 'update') {
                    throw new InvalidArgumentException('Restore a term snapshot onto its existing original term ID.');
                }
                $backup = NativeResource::restore('terms', $input['snapshot_id'], $object->name . ':' . $id);
                $fields = array_intersect_key($backup['document'], array_flip(['name', 'slug', 'description', 'parent']));
            }
            if (!is_array($fields) || array_diff(array_keys($fields), ['name', 'slug', 'description', 'parent']) || strlen(wp_json_encode($fields)) > 65536) {
                throw new InvalidArgumentException('Use bounded native term name/slug/description/parent fields.');
            }
            foreach (['name', 'slug', 'description'] as $key) {
                if (isset($fields[$key]) && (!is_string($fields[$key]) || sanitize_text_field($fields[$key]) !== $fields[$key])) {
                    throw new InvalidArgumentException('Term metadata requires plain text.');
                }
            }
            if (($action === 'create' || array_key_exists('name', $fields)) && (!is_string($fields['name'] ?? null) || trim($fields['name']) === '' || trim($fields['name']) !== $fields['name'] || strlen($fields['name']) > 200)) {
                throw new InvalidArgumentException('A native term name is required.');
            }
            if (isset($fields['parent'])) {
                if (!is_int($fields['parent']) || $fields['parent'] < 0 || !$object->hierarchical && $fields['parent'] !== 0) {
                    throw new InvalidArgumentException('Use a valid native hierarchical parent term ID.');
                }
                if ($fields['parent'] !== 0 && (!term_exists($fields['parent'], $object->name) || $fields['parent'] === $id || $id && term_is_ancestor_of($id, $fields['parent'], $object->name))) {
                    throw new InvalidArgumentException('Parent term is missing, foreign or would create a hierarchy cycle.');
                }
            }
            if (!empty($input['dry_run'])) {
                return ['dry_run' => true, 'changed' => false, 'revision' => $before === null ? null : NativeResource::revision($before)];
            }
            if ($before !== null) {
                $snapshot = NativeResource::snapshot('terms', $object->name . ':' . $id, $before);
                NativeResource::expect(self::state($input), $input);
            }
            self::taxonomy($input);
            if (!current_user_can($action === 'create' ? $object->cap->manage_terms : 'edit_term', $id)) {
                throw new InvalidArgumentException('Native term permission changed before persistence.');
            }
            MutationGuard::check();
            $dispatched = true;
            $result = $action === 'create' ? wp_insert_term($fields['name'], $object->name, $fields) : wp_update_term($id, $object->name, $fields);
            if (is_wp_error($result)) {
                throw new InvalidArgumentException($result->get_error_message());
            }
            $id = (int) $result['term_id'];
            $after = self::state(array_replace($input, ['id' => $id]));
            foreach ($fields as $key => $value) {
                $expected = $key === 'slug' ? sanitize_title($value) : $value;
                if (($after['document'][$key] ?? null) !== $expected) {
                    throw new InvalidArgumentException('Native term persistence transformed an authored field; inspect the observed ID.');
                }
            }
            return ['id' => $id, 'changed' => true, 'snapshot_id' => $snapshot, 'revision' => NativeResource::revision($after)];
        } catch (\Throwable $error) {
            $failure = NativeResource::failure($error, $snapshot, $dispatched);
            $failure->add_data(array_replace((array) $failure->get_error_data(), ['observed_id' => $id ?: null]));
            return $failure;
        }
    }
}
