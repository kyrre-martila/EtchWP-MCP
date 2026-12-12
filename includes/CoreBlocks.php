<?php

declare(strict_types=1);

namespace EtchWpMcp;

use InvalidArgumentException;

/** Verified core presentation blocks, not an arbitrary registered-renderer executor. */
final class CoreBlocks
{
    public static function supports(?string $name): bool
    {
        return $name !== null && str_starts_with($name, 'core/') && \WP_Block_Type_Registry::get_instance()->is_registered($name);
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

    private static function voidMarkup(string $html): string
    {
        // KSES may normalize the optional XML slash/spacing on HTML void tags.
        return preg_replace('@(<(?:area|base|br|col|embed|hr|img|input|link|meta|param|source|track|wbr)\b[^>]*?)\s*/?>@i', '$1>', $html);
    }

    public static function markup(array $block): void
    {
        $html = $block['innerHTML'];
        if (!is_string($html) || strlen($html) > 131072 || self::voidMarkup(wp_kses_post($html)) !== self::voidMarkup($html) || preg_match('/<!--\s*\/?wp:/i', $html)) {
            throw new InvalidArgumentException('Block markup requires bounded WordPress-safe HTML without hidden block delimiters.');
        }
        if (implode('', array_filter($block['innerContent'], 'is_string')) !== $html || count(array_filter($block['innerContent'], static fn ($part): bool => $part === null)) !== count($block['innerBlocks'])) {
            throw new InvalidArgumentException('Block markup and child placeholders must match the native parsed representation.');
        }
        foreach ($block['innerContent'] as $chunk) {
            if ($chunk !== null && !is_string($chunk)) {
                throw new InvalidArgumentException('Native block content chunks must be strings or child placeholders.');
            }
        }
    }

    public static function catalogue(): array
    {
        $items = [];
        foreach (\WP_Block_Type_Registry::get_instance()->get_all_registered() as $type) {
            $items[] = ['name' => $type->name, 'attributes' => $type->get_attributes(), 'parent' => $type->parent, 'ancestor' => $type->ancestor, 'supports' => $type->supports];
        }
        return ['items' => $items, 'scope' => 'Installed WordPress block registry. Store the native parsed representation. WordPress and the installed provider determine rendering.'];
    }
}
