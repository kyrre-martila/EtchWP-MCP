<?php

declare(strict_types=1);

namespace EtchWpMcp;

use InvalidArgumentException;

/** Policy for explicitly authorized native browser scripts. */
final class ScriptPolicy
{
    public const MAX_BYTES = 65536;

    public static function allowed(): bool
    {
        return (!defined('ETCHWP_MCP_ALLOW_SCRIPTS') || ETCHWP_MCP_ALLOW_SCRIPTS === true)
            && current_user_can('unfiltered_html');
    }

    public static function requirePermission(): void
    {
        if (!self::allowed()) {
            throw new InvalidArgumentException('Native script authoring requires unfiltered_html and must not be disabled by site policy.');
        }
    }

    /** Convert readable authoring input to the native storage representation. */
    public static function normalize(mixed $script): array
    {
        self::requirePermission();
        if (is_array($script) && array_keys($script) === ['source'] && is_string($script['source'])) {
            $script = ['code' => base64_encode($script['source'])];
        }
        self::validate($script);
        return $script;
    }

    /** Validate the native storage representation without executing it. */
    public static function validate(mixed $script): void
    {
        self::requirePermission();
        if (!is_array($script) || !is_string($script['code'] ?? null)) {
            throw new InvalidArgumentException('Native script must contain a Base64 code string.');
        }
        $encoded = $script['code'];
        if (strlen($encoded) > 4 * (int) ceil(self::MAX_BYTES / 3)) {
            throw new InvalidArgumentException('Native script exceeds the size limit.');
        }
        $code = base64_decode($encoded, true);
        if (
            $code === false || strlen($code) > self::MAX_BYTES
            || preg_match('//u', $code) !== 1 || str_contains($code, "\0") || stripos($code, '</script') !== false
        ) {
            throw new InvalidArgumentException('Native script requires valid Base64 UTF-8 source.');
        }
    }

    /** Decode stored source for inspection without changing native content. */
    public static function source(array $script): ?string
    {
        if (!is_string($script['code'] ?? null)) {
            return null;
        }
        $source = base64_decode($script['code'], true);
        return $source !== false && preg_match('//u', $source) === 1 ? $source : null;
    }

    public static function unsafeRawHtml(array $attrs): bool
    {
        $value = $attrs['unsafe'] ?? '';
        return is_string($value) && (in_array($value, ['true', '1', 'yes', 'on'], true) || str_contains($value, '{'));
    }

    /** Count script-bearing blocks, including nested native blocks. */
    public static function inventory(array $blocks): array
    {
        $scripts = [];
        foreach ($blocks as $block) {
            $name = $block['blockName'] ?? '';
            $attrs = $block['attrs'] ?? [];
            if (str_starts_with($name, 'etch/') && array_key_exists('script', $attrs)) {
                $key = hash('sha256', serialize([$name, $attrs['script']]));
                $scripts[$key] = ($scripts[$key] ?? 0) + 1;
            }
            if ($name === 'etch/raw-html' && self::unsafeRawHtml($attrs)) {
                $key = hash('sha256', serialize([$name, $attrs['unsafe'], $attrs['content'] ?? '']));
                $scripts[$key] = ($scripts[$key] ?? 0) + 1;
            }
            foreach (self::inventory($block['innerBlocks'] ?? []) as $key => $count) {
                $scripts[$key] = ($scripts[$key] ?? 0) + $count;
            }
        }
        ksort($scripts);
        return $scripts;
    }

    /** Resolve executable content through native reusable references, with a bounded graph. */
    public static function effectiveInventory(array $blocks, int $depth = 0, ?int &$budget = null, array $stack = []): array
    {
        $budget ??= 10000;
        if ($depth > 32 || ($budget -= count($blocks)) < 0) {
            throw new InvalidArgumentException('Native script reference graph exceeds its limits.');
        }
        $scripts = [];
        foreach ($blocks as $block) {
            $attrs = $block['attrs'] ?? [];
            $name = $block['blockName'] ?? '';
            $children = $block['innerBlocks'] ?? [];
            $local = $block;
            $local['innerBlocks'] = [];
            $found = self::inventory([$local]);
            $reference = null;
            $content = null;
            if (in_array($name, ['etch/component', 'core/block', 'core/navigation'], true) && !empty($attrs['ref'])) {
                $reference = 'post:' . (int) $attrs['ref'];
                $post = get_post((int) $attrs['ref']);
                $content = $post ? $post->post_content : null;
            } elseif ($name === 'core/template-part') {
                $reference = ($attrs['theme'] ?? get_stylesheet()) . '//' . ($attrs['slug'] ?? '');
                $part = get_block_template($reference, 'wp_template_part');
                $content = $part ? $part->content : null;
            }
            if ($content !== null) {
                if (in_array($reference, $stack, true)) {
                    throw new InvalidArgumentException('Native script reference cycle detected.');
                }
                foreach (self::effectiveInventory(parse_blocks($content), $depth + 1, $budget, [...$stack, $reference]) as $key => $count) {
                    $signature = hash('sha256', $reference . ':' . $key);
                    $found[$signature] = ($found[$signature] ?? 0) + $count;
                }
            }
            foreach (self::effectiveInventory($children, $depth + 1, $budget, $stack) as $key => $count) {
                $found[$key] = ($found[$key] ?? 0) + $count;
            }
            foreach ($found as $key => $count) {
                $scripts[$key] = ($scripts[$key] ?? 0) + $count;
            }
        }
        ksort($scripts);
        return $scripts;
    }

    public static function requireForChange(array $before, array $after): void
    {
        if (self::effectiveInventory($before) !== self::effectiveInventory($after)) {
            self::requirePermission();
        }
    }
}
