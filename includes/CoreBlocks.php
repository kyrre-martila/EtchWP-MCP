<?php

declare(strict_types=1);

namespace EtchWpMcp;

use InvalidArgumentException;

/** Verified core presentation blocks, not an arbitrary registered-renderer executor. */
final class CoreBlocks
{
    private const TYPES = ['paragraph', 'heading', 'list', 'list-item', 'quote', 'pullquote', 'preformatted', 'code', 'verse', 'spacer', 'separator', 'group', 'columns', 'column', 'buttons', 'button', 'details', 'table', 'media-text', 'cover', 'image', 'gallery', 'audio', 'video', 'query', 'query-pagination', 'query-pagination-previous', 'query-pagination-numbers', 'query-pagination-next', 'shortcode'];

    public static function supports(?string $name): bool
    {
        return $name !== null && str_starts_with($name, 'core/') && in_array(substr($name, 5), self::TYPES, true);
    }

    private static function type(string $name): \WP_Block_Type
    {
        $type = \WP_Block_Type_Registry::get_instance()->get_registered($name);
        if (!self::supports($name) || !$type) {
            throw new InvalidArgumentException('Choose an installed verified core presentation block.');
        }
        if ($type->render_callback !== null) {
            if (!is_string($type->render_callback) || !function_exists($type->render_callback)) {
                throw new InvalidArgumentException('Core presentation renderer ownership cannot be verified.');
            }
            $reflection = new \ReflectionFunction($type->render_callback);
            $expected = realpath(ABSPATH . WPINC . '/blocks/' . substr($name, 5) . '.php');
            if (!$expected || realpath((string) $reflection->getFileName()) !== $expected) {
                throw new InvalidArgumentException('Core presentation renderer was replaced; use its provider contract.');
            }
        }
        return $type;
    }

    public static function verifyRenderer(string $name): void
    {
        self::type($name);
    }

    public static function parents(string $name): array
    {
        return match ($name) {
            'core/query-pagination' => ['core/query'],
            'core/query-pagination-previous', 'core/query-pagination-numbers', 'core/query-pagination-next' => ['core/query-pagination'],
            default => self::type($name)->parent ?? [],
        };
    }

    public static function attributes(string $name, array $attrs): void
    {
        $type = self::type($name);
        $schema = $type->get_attributes();
        if (count($attrs) > 100 || array_diff(array_keys($attrs), array_keys($schema))) {
            throw new InvalidArgumentException('Use the installed core block attribute schema. Unknown existing data is preserved when untouched.');
        }
        NativeBlocks::safeValue($attrs);
        if ($name === 'core/query' && ($attrs['query'] ?? null) !== ['inherit' => true]) {
            throw new InvalidArgumentException('Only inherited main queries are supported; query must contain inherit: true only.');
        }
        if ($name === 'core/query' && !empty($attrs['enhancedPagination']) && !(current_user_can('edit_posts') && current_user_can('manage_options'))) {
            throw new InvalidArgumentException('Enhanced pagination requires native Etch authoring permissions.');
        }
        if (!empty($attrs['metadata']['bindings'])) {
            throw new InvalidArgumentException('Core block bindings need a verified public source policy; use native Etch dynamic blocks.');
        }
        foreach ($attrs as $key => $value) {
            if (isset($schema[$key]['source'])) {
                throw new InvalidArgumentException('Core source attributes are derived from serialized markup; omit them from attrs.');
            }
            $valid = rest_validate_value_from_schema($value, $schema[$key], 'attrs.' . $key);
            if (is_wp_error($valid)) {
                throw new InvalidArgumentException('Native core block attribute validation failed: ' . $valid->get_error_message()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception is internal validation data, not HTML output; escape at the rendering boundary.
            }
        }
        foreach (['id', 'mediaId', 'backgroundId'] as $key) {
            if (!empty($attrs[$key]) && in_array($name, ['core/image', 'core/media-text', 'core/cover', 'core/audio', 'core/video'], true)) {
                $post = get_post($attrs[$key]);
                if (!$post || $post->post_type !== 'attachment' || !current_user_can('read_post', $post->ID)) {
                    throw new InvalidArgumentException('Core media blocks require readable native attachment identities.');
                }
            }
        }
    }

    private static function voidMarkup(string $html): string
    {
        // KSES may normalize the optional XML slash/spacing on HTML void tags.
        return preg_replace('@(<(?:area|base|br|col|embed|hr|img|input|link|meta|param|source|track|wbr)\b[^>]*?)\s*/?>@i', '$1>', $html);
    }

    /** Store native shortcode content without invoking provider callbacks. */
    private static function shortcode(array $block): void
    {
        $html = $block['innerHTML'];
        if ($block['innerBlocks'] || !is_string($html) || $block['innerContent'] !== [$html] || strlen($html) > 131072 || str_contains($html, '<!--')) {
            throw new InvalidArgumentException('Shortcode blocks require bounded native leaf content without hidden block comments.');
        }
        // Match the native editor's HTML capability boundary. Shortcode names,
        // attributes and enclosing content belong to WordPress and the provider.
        if (!current_user_can('unfiltered_html') && wp_kses_post($html) !== $html) {
            throw new InvalidArgumentException('Shortcode content must respect WordPress HTML permissions.');
        }
    }

    public static function markup(array $block): void
    {
        self::attributes($block['blockName'], $block['attrs']);
        if ($block['blockName'] === 'core/shortcode') {
            self::shortcode($block);
            return;
        }
        if (in_array($block['blockName'], ['core/query-pagination-previous', 'core/query-pagination-numbers', 'core/query-pagination-next'], true) && ($block['innerBlocks'] || $block['innerHTML'] !== '')) {
            throw new InvalidArgumentException('Native pagination controls must be empty dynamic leaf blocks.');
        }
        $html = $block['innerHTML'];
        if (!is_string($html) || strlen($html) > 131072 || self::voidMarkup(wp_kses_post($html)) !== self::voidMarkup($html) || str_contains($html, '<!--')) {
            throw new InvalidArgumentException('Core presentation markup requires bounded native KSES-safe HTML without hidden block comments.');
        }
        if (implode('', array_filter($block['innerContent'], 'is_string')) !== $html || count(array_filter($block['innerContent'], static fn ($part): bool => $part === null)) !== count($block['innerBlocks'])) {
            throw new InvalidArgumentException('Core markup and child placeholders must match the native parsed representation.');
        }
        foreach ($block['innerContent'] as $chunk) {
            if ($chunk !== null && !is_string($chunk)) {
                throw new InvalidArgumentException('Native core content chunks must be strings or child placeholders.');
            }
        }
        // Static core markup does not acquire Etch expression or shortcode execution semantics.
        if (preg_match('/\[[a-zA-Z_][^]]*\]/', $html)) {
            throw new InvalidArgumentException('Core presentation markup must not introduce executable shortcode candidates.');
        }
    }

    public static function catalogue(): array
    {
        $items = [];
        foreach (self::TYPES as $name) {
            try {
                $type = self::type('core/' . $name);
                $items[] = ['name' => $type->name, 'attributes' => $type->get_attributes(), 'parent' => $type->parent, 'ancestor' => $type->ancestor, 'supports' => $type->supports];
            } catch (InvalidArgumentException $error) {
                $items[] = ['name' => 'core/' . $name, 'unavailable' => $error->getMessage()];
            }
        }
        return ['items' => $items, 'scope' => 'Verified installed core presentation blocks. Serialized parsed HTML is required; bindings and arbitrary provider callbacks are excluded. Native shortcode blocks preserve provider syntax subject to WordPress HTML permissions. Native Etch blocks use the authoring guide.'];
    }
}
