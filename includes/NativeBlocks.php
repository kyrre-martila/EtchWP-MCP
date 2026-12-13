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
        if (array_key_exists('script', $attrs) && str_starts_with($name, 'etch/')) {
            ScriptPolicy::validate($attrs['script']);
            unset($attrs['script']);
        }
        if ($name === 'core/block') {
            $ref = $attrs['ref'] ?? null;
            $post = is_int($ref) ? get_post($ref) : null;
            if (!$post || $post->post_type !== 'wp_block' || $post->post_status !== 'publish' || get_post_meta($ref, 'etch_component_html_key', true) || !current_user_can('read_post', $ref)) {
                throw new InvalidArgumentException('Pattern references require an authorized published native pattern. Use etch/component for components.');
            }
            return;
        }
        if ($name === 'core/template-part') {
            $slug = $attrs['slug'] ?? '';
            $theme = $attrs['theme'] ?? get_stylesheet();
            if (!is_string($slug) || !is_string($theme) || $slug === '' || str_contains($theme, '//')) {
                throw new InvalidArgumentException('Invalid native template-part identity.');
            }
            $tag = $attrs['tagName'] ?? 'div';
            if (!is_string($tag) || !isset(wp_kses_allowed_html('post')[strtolower($tag)])) {
                throw new InvalidArgumentException('Template-part wrapper must be a WordPress post HTML tag.');
            }
            $part = get_block_template($theme . '//' . $slug, 'wp_template_part');
            if ($part && !empty($part->wp_id) && !current_user_can('read_post', $part->wp_id)) {
                throw new InvalidArgumentException('WordPress denied access to this template part.');
            }
            return;
        }
        if ($name === 'etch/raw-html') {
            $html = $attrs['content'] ?? '';
            if (!is_string($html) || strlen($html) > 65536 || preg_match('/<!--\s*\/?wp:/i', $html)) {
                throw new InvalidArgumentException('Raw HTML requires bounded markup. Supply embedded blocks as parsed block records.');
            }
            if (ScriptPolicy::unsafeRawHtml($attrs)) {
                ScriptPolicy::requirePermission();
                if (!\Etch\Services\SettingsService::get_instance()->get_setting('allow_raw_html_unsafe_usage')) {
                    throw new InvalidArgumentException('Etch must enable its native unsafe raw HTML setting.');
                }
            } elseif (wp_kses_post($html) !== $html) {
                throw new InvalidArgumentException('Safe raw HTML must pass WordPress post KSES.');
            }
            return;
        }
        if (str_starts_with($name, 'core/navigation')) {
            NavigationAbilities::attributes($name, $attrs);
            return;
        }
        if (in_array($name, ['etch/loop', 'etch/condition', 'etch/dynamic-image'], true)) {
            if ($name === 'etch/dynamic-image') {
                BlockEditor::validateElement($attrs + ['tag' => 'img']);
            }
            if (isset($attrs['loopParams']) && !is_array($attrs['loopParams'])) {
                throw new InvalidArgumentException('Native loop parameters must be an object.');
            }
            return;
        }
        if ($name !== 'etch/component') {
            return;
        }
        $ref = $attrs['ref'] ?? null;
        $post = is_int($ref) ? get_post($ref) : null;
        if (!$post || $post->post_type !== 'wp_block' || $post->post_status !== 'publish' || !get_post_meta($ref, 'etch_component_html_key', true) || !current_user_can('read_post', $ref)) {
            throw new InvalidArgumentException('Component reference is missing or unauthorized.');
        }
        self::safeValue($attrs['attributes'] ?? []);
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
        } elseif (is_array($value)) {
            foreach ($value as $item) {
                self::safeValue($item, $depth + 1);
            }
        } elseif (!is_null($value) && !is_bool($value) && !is_int($value) && !is_float($value)) {
            throw new InvalidArgumentException('Properties must be bounded JSON values.');
        }
    }

    public static function properties(array $properties, int $depth = 0): void
    {
        if ($depth > 16 || strlen(wp_json_encode($properties)) > 65536 || !array_is_list($properties) || count($properties) > 100) {
            throw new InvalidArgumentException('Properties must be a list of at most 100 native definitions.');
        }
        $keys = [];
        foreach ($properties as $property) {
            if (!is_array($property) || !is_string($property['key'] ?? null) || $property['key'] === '' || isset($keys[$property['key']]) || !is_string($property['name'] ?? null)) {
                throw new InvalidArgumentException('Property keys must be valid and unique; names are required.');
            }
            $keys[$property['key']] = true;
            $default = $property['default'] ?? null;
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
                if (!$ref || $ref === $owner || in_array($ref, $stack, true)) {
                    throw new InvalidArgumentException('Component cycle detected.');
                }
                self::attributes('etch/component', $block['attrs']);
                self::graph(parse_blocks(get_post($ref)->post_content), $owner, [...$stack, $ref], $depth + 1, $budget);
            }
            self::graph($block['innerBlocks'] ?? [], $owner, $stack, $depth + 1, $budget);
        }
    }
}
