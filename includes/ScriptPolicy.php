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
        return defined('ETCHWP_MCP_ALLOW_SCRIPTS')
            && ETCHWP_MCP_ALLOW_SCRIPTS === true
            && current_user_can('unfiltered_html');
    }

    public static function requirePermission(): void
    {
        if (!self::allowed()) {
            throw new InvalidArgumentException('Native script authoring requires explicit site opt-in and unfiltered_html.');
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
        if (!is_array($script) || array_keys($script) !== ['code'] || !is_string($script['code'])) {
            throw new InvalidArgumentException('Native script must contain a Base64 code string.');
        }
        $encoded = $script['code'];
        if (strlen($encoded) > 4 * (int) ceil(self::MAX_BYTES / 3)) {
            throw new InvalidArgumentException('Native script exceeds the size limit.');
        }
        $code = base64_decode($encoded, true);
        if (
            $code === false || base64_encode($code) !== $encoded || strlen($code) > self::MAX_BYTES
            || preg_match('//u', $code) !== 1 || str_contains($code, "\0") || stripos($code, '</script') !== false
        ) {
            throw new InvalidArgumentException('Native script requires canonical Base64 UTF-8 source.');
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

    /** Count script-bearing blocks, including nested native blocks. */
    public static function inventory(array $blocks): array
    {
        $scripts = [];
        foreach ($blocks as $block) {
            if (array_key_exists('script', $block['attrs'] ?? [])) {
                $key = hash('sha256', serialize([$block['blockName'], $block['attrs']['script']]));
                $scripts[$key] = ($scripts[$key] ?? 0) + 1;
            }
            foreach (self::inventory($block['innerBlocks'] ?? []) as $key => $count) {
                $scripts[$key] = ($scripts[$key] ?? 0) + $count;
            }
        }
        ksort($scripts);
        return $scripts;
    }

    public static function requireForChange(array $before, array $after): void
    {
        if (self::inventory($before) !== self::inventory($after)) {
            self::requirePermission();
        }
    }
}
