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
        if ($name === 'core/query' && !empty($attrs['enhancedPagination'])) {
            throw new InvalidArgumentException('Enhanced pagination is not supported; use native full-page navigation.');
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

    /** Only explicitly reviewed provider syntax; never invoke a shortcode during validation. */
    private static function shortcode(array $block): void
    {
        $html = $block['innerHTML'];
        if ($block['attrs'] || $block['innerBlocks'] || !is_string($html) || $block['innerContent'] !== [$html] || strlen($html) > 512) {
            throw new InvalidArgumentException('Shortcode blocks require a single static shortcode and no attributes or children.');
        }
        $text = trim($html);
        // Restrict the grammar before using WordPress parsing: no nested tags,
        // duplicate attributes, enclosing content, expressions or arbitrary strings.
        if (!preg_match('/\A\[contact-form-7[ \t]+id="([1-9][0-9]{0,9})"[ \t]*\/?\]\z/', $text, $match)) {
            throw new InvalidArgumentException('Only contact-form-7 with a numeric id attribute is approved.');
        }
        global $shortcode_tags;
        $tag = 'contact-form-7';
        if (!shortcode_exists($tag) || ($shortcode_tags[$tag] ?? null) !== 'wpcf7_contact_form_tag_func' || !function_exists('wpcf7_contact_form_tag_func') || !defined('WPCF7_PLUGIN_DIR')) {
            throw new InvalidArgumentException('The approved Contact Form 7 provider is not installed or its callback was replaced.');
        }
        $reflection = new \ReflectionFunction('wpcf7_contact_form_tag_func');
        $expected = realpath(WPCF7_PLUGIN_DIR . '/includes/contact-form-functions.php');
        if (!$expected || realpath((string) $reflection->getFileName()) !== $expected) {
            throw new InvalidArgumentException('Contact Form 7 callback ownership cannot be verified.');
        }
        if (!preg_match('/\A' . get_shortcode_regex([$tag]) . '\z/s', $text, $parts) || shortcode_parse_atts($parts[3]) !== ['id' => $match[1]]) {
            throw new InvalidArgumentException('Invalid native shortcode syntax.');
        }
        $post = get_post((int) $match[1]);
        if (!$post || $post->post_type !== 'wpcf7_contact_form' || !current_user_can('read_post', $post->ID)) {
            throw new InvalidArgumentException('Shortcode requires a readable Contact Form 7 form.');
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
        return ['items' => $items, 'scope' => 'Verified installed core presentation blocks. Serialized parsed HTML is required; bindings and arbitrary provider callbacks are excluded. Shortcode authoring is limited to explicitly approved provider syntax. Native Etch blocks use the authoring guide.'];
    }
}
