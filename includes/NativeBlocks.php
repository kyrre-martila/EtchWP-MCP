<?php

declare(strict_types=1);

namespace EtchWpMcp;

use InvalidArgumentException;

/** Additional verified native blocks with opt-in scripts and bounded HTML. */
final class NativeBlocks
{
    public static function special(string $name): bool
    {
        return in_array($name, ['core/block', 'core/template-part', 'etch/raw-html', 'etch/component', 'etch/slot-content', 'etch/slot-placeholder', 'core/post-content', 'etch/loop', 'etch/condition', 'etch/dynamic-image', 'core/navigation', 'core/navigation-link', 'core/navigation-submenu'], true);
    }

    public static function attributes(string $name, array $attrs): void
    {
        if (array_key_exists('script', $attrs) && in_array($name, ['etch/component', 'etch/loop', 'etch/condition', 'etch/dynamic-image'], true)) {
            ScriptPolicy::validate($attrs['script']);
            unset($attrs['script']);
        }
        if ($name === 'core/block') {
            $ref = $attrs['ref'] ?? null;
            $post = is_int($ref) ? get_post($ref) : null;
            if (array_diff(array_keys($attrs), ['ref']) || !$post || $post->post_type !== 'wp_block' || $post->post_status !== 'publish' || get_post_meta($ref, 'etch_component_html_key', true) || !current_user_can('read_post', $ref) || !current_user_can('edit_post', $ref)) {
                throw new InvalidArgumentException('Pattern references require an authorized published native pattern. Use etch/component for components.');
            }
            return;
        }
        if ($name === 'core/template-part') {
            $slug = $attrs['slug'] ?? '';
            if (array_diff(array_keys($attrs), ['slug', 'theme', 'area', 'tagName', 'className']) || !is_string($slug) || $slug === '' || strlen($slug) > 200 || sanitize_title($slug) !== $slug || ($attrs['theme'] ?? get_stylesheet()) !== get_stylesheet() || !current_user_can('edit_theme_options')) {
                throw new InvalidArgumentException('Template-part references require a canonical current-theme slug and native theme permissions.');
            }
            if (isset($attrs['tagName']) && !in_array($attrs['tagName'], ['header', 'footer', 'section', 'div', 'aside', 'nav'], true)) {
                throw new InvalidArgumentException('Unsupported template-part semantic wrapper.');
            }
            if (isset($attrs['className']) && (!is_string($attrs['className']) || strlen($attrs['className']) > 1000 || !preg_match('/\A[a-zA-Z0-9_ -]*\z/', $attrs['className']))) {
                throw new InvalidArgumentException('Template-part classes require plain bounded class tokens.');
            }
            if (isset($attrs['area']) && !in_array($attrs['area'], array_column(get_allowed_block_template_part_areas(), 'area'), true)) {
                throw new InvalidArgumentException('Choose a registered native template-part area.');
            }
            $part = get_block_template(get_stylesheet() . '//' . $slug, 'wp_template_part');
            if (!$part || ($part->status ?? 'publish') !== 'publish' || !empty($part->wp_id) && (!current_user_can('read_post', $part->wp_id) || !current_user_can('edit_post', $part->wp_id))) {
                throw new InvalidArgumentException('Native template part is missing or unauthorized.');
            }
            return;
        }
        if ($name === 'etch/raw-html') {
            $html = $attrs['content'] ?? '';
            if (array_diff(array_keys($attrs), ['content', 'unsafe']) || ($attrs['unsafe'] ?? '') !== '' || !is_string($html) || strlen($html) > 65536 || str_contains($html, '<!--') || (current_user_can('unfiltered_html') ? wp_kses($html, array_merge(wp_kses_allowed_html('post'), ['iframe' => ['src' => true, 'title' => true, 'width' => true, 'height' => true, 'loading' => true, 'allowfullscreen' => true, 'referrerpolicy' => true, 'class' => true, 'style' => true]]), ['https']) !== $html && wp_kses_post($html) !== $html : wp_kses_post($html) !== $html) || preg_match('/\[[a-zA-Z_][^]]*\]/', $html)) {
                throw new InvalidArgumentException('Raw HTML requires bounded safe HTML without unsafe flags, shortcodes or embedded blocks.');
            }
            return;
        }
        if (str_starts_with($name, 'core/navigation')) {
            NavigationAbilities::attributes($name, $attrs);
            return;
        }
        if (in_array($name, ['etch/loop', 'etch/condition', 'etch/dynamic-image'], true)) {
            DynamicPolicy::block($name, $attrs);
            return;
        }
        if ($name === 'core/post-content') {
            if ($attrs) {
                throw new InvalidArgumentException('Post-content uses its native empty attributes contract.');
            }
            return;
        }
        $allowed = $name === 'etch/component' ? ['ref', 'attributes'] : ['name'];
        if (array_diff(array_keys($attrs), $allowed)) {
            throw new InvalidArgumentException('Unsupported native component/slot attribute.');
        }
        if ($name !== 'etch/component') {
            if (!is_string($attrs['name'] ?? null) || !preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]{0,63}\z/', $attrs['name'])) {
                throw new InvalidArgumentException('Slots require a stable name.');
            }
            return;
        }
        $ref = $attrs['ref'] ?? null;
        $post = is_int($ref) ? get_post($ref) : null;
        if (!$post || $post->post_type !== 'wp_block' || $post->post_status !== 'publish' || !get_post_meta($ref, 'etch_component_html_key', true) || !current_user_can('edit_post', $ref)) {
            throw new InvalidArgumentException('Component reference is missing or unauthorized.');
        }
        self::safeValue($attrs['attributes'] ?? []);
        $definitions = get_post_meta($ref, 'etch_component_properties', true) ?: [];
        $keys = self::instanceKeys($definitions);
        if (!is_array($attrs['attributes'] ?? []) || array_diff(array_keys($attrs['attributes'] ?? []), $keys)) {
            throw new InvalidArgumentException('Component instance properties must exist in its definition.');
        }
    }

    private static function instanceKeys(array $definitions, int $depth = 0): array
    {
        if ($depth > 16 || count($definitions) > 100 || strlen(wp_json_encode($definitions)) > 65536) {
            throw new InvalidArgumentException('Native component property nesting exceeds its bound.');
        }
        $keys = array_column($definitions, 'key');
        foreach ($definitions as $definition) {
            if (($definition['type']['primitive'] ?? '') === 'string' && ($definition['type']['specialized'] ?? '') === 'condition') {
                $keys = array_merge($keys, self::instanceKeys($definition['properties'] ?? [], $depth + 1));
            }
        }
        return $keys;
    }

    public static function safeValue(mixed $value, int $depth = 0): void
    {
        if ($depth > 16 || strlen(wp_json_encode($value)) > 65536) {
            throw new InvalidArgumentException('Property value exceeds its bounds.');
        }
        if (is_string($value)) {
            $inspection = preg_replace('/[\x00-\x20]+/', '', html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if (wp_kses_post($value) !== $value || preg_match('/(?:javascript|vbscript|data|file):|<\/?script\b/i', $inspection)) {
                throw new InvalidArgumentException('Unsafe component property value.');
            }
            $safe = self::text($value);
            if (preg_match('/[{}]/', $safe) || preg_match('/\[[a-zA-Z_][^]]*\]/', $safe)) {
                throw new InvalidArgumentException('Unsupported expression or shortcode in component value.');
            }
        } elseif (is_array($value)) {
            foreach ($value as $item) {
                self::safeValue($item, $depth + 1);
            }
        } elseif (!is_null($value) && !is_bool($value) && !is_int($value) && !is_float($value)) {
            throw new InvalidArgumentException('Properties must be bounded JSON values.');
        }
    }

    public static function text(string $value): string
    {
        return DynamicPolicy::text($value);
    }

    public static function properties(array $properties, int $depth = 0): void
    {
        if ($depth > 16 || strlen(wp_json_encode($properties)) > 65536 || !array_is_list($properties) || count($properties) > 100) {
            throw new InvalidArgumentException('Properties must be a list of at most 100 native definitions.');
        }
        $keys = [];
        foreach ($properties as $property) {
            if (!is_array($property) || !preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*\z/', $property['key'] ?? '') || isset($keys[$property['key']]) || !is_string($property['name'] ?? null)) {
                throw new InvalidArgumentException('Property keys must be valid and unique; names are required.');
            }
            $keys[$property['key']] = true;
            if (!in_array($property['type']['primitive'] ?? '', ['string', 'number', 'boolean', 'object', 'array'], true)) {
                throw new InvalidArgumentException('Unsupported native property primitive.');
            }
            $default = $property['default'] ?? null;
            $primitive = $property['type']['primitive'];
            if (
                $default !== null && !match ($primitive) {
                'string' => is_string($default), 'number' => is_int($default) || is_float($default), 'boolean' => is_bool($default), 'array', 'object' => is_array($default)
                }
            ) {
                throw new InvalidArgumentException('Property default must match its primitive type.');
            }
            self::safeValue($default);
            if (isset($property['properties'])) {
                self::properties($property['properties'], $depth + 1);
            }
            if (class_exists(\Etch\Blocks\Types\ComponentProperty\ComponentProperty::class) && !\Etch\Blocks\Types\ComponentProperty\ComponentProperty::from_array($property)) {
                throw new InvalidArgumentException('The native property factory rejected this definition.');
            }
        }
    }

    public static function graph(array $blocks, int $owner = 0, array $stack = [], int $depth = 0, ?int &$budget = null): void
    {
        $budget ??= 10000;
        if (($budget -= count($blocks)) < 0 || $depth > 32) {
            throw new InvalidArgumentException('Component graph exceeds 32 levels.');
        }
        foreach ($blocks as $block) {
            if (($block['blockName'] ?? '') === 'etch/component') {
                $ref = $block['attrs']['ref'] ?? 0;
                if ($ref === $owner || in_array($ref, $stack, true)) {
                    throw new InvalidArgumentException('Component cycle detected.');
                }
                self::attributes('etch/component', $block['attrs']);
                self::graph(parse_blocks(get_post($ref)->post_content), $owner, [...$stack, $ref], $depth + 1, $budget);
            }
            self::graph($block['innerBlocks'] ?? [], $owner, $stack, $depth + 1, $budget);
        }
    }
}
