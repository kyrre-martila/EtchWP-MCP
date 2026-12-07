<?php

declare(strict_types=1);

namespace EtchWpMcp;

use Automatic_CSS\Model\Config\Framework;
use Automatic_CSS\Model\Generated_Inventory;
use InvalidArgumentException;

/** Protection only: no ACSS settings updates, generation, import or inventory-cache writes. */
final class StyleOwnership
{
    public static function assertEditable(string $kind, ?array $before, ?array $after): void
    {
        if (!defined('ACSS_PLUGIN_FILE')) {
            return;
        }
        [$classes, $variables] = self::catalogue();
        foreach ([$before, $after] as $entry) {
            if ($entry === null) {
                continue;
            }
            $body = $entry['css'] ?? '';
            if ($kind === 'styles') {
                $body = \Etch\Blocks\Utilities\CssProcessor::preprocess_css($body, $entry['selector'] ?? '');
            }
            $css = $kind === 'styles' ? ($entry['selector'] ?? '') . ' {' . $body . '}' : $body;
            $css = CssValidator::inspectionText($css);
            if (preg_match('~(?:automatic-css/|automaticcss[-_]|@import[^;]*automatic(?:[.-])css)~i', $css) || ($kind === 'stylesheets' && preg_match('/\A(?:automatic[.-]?css|acss)(?:\b|[-_])/i', $entry['name'] ?? ''))) {
                throw new InvalidArgumentException('Do not import or duplicate Automatic.css generated stylesheets into native Etch CSS.');
            }
            // These static parsers inspect strings without loading/writing the ACSS inventory.
            foreach (Generated_Inventory::parse_classes($css) as $class) {
                if (isset($classes[$class])) {
                    throw new InvalidArgumentException('Automatic.css owns class ' . $class . '. Reuse it on page elements; do not redefine it in native CSS.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception is internal validation data, not HTML output; escape at the rendering boundary.
                }
            }
            foreach (Generated_Inventory::parse_variables($css) as $variable) {
                if (isset($variables[$variable])) {
                    throw new InvalidArgumentException('Automatic.css owns --' . $variable . '. Use var(--' . $variable . ') without redefining it. Use manage-acss for native framework configuration.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception is internal validation data, not HTML output; escape at the rendering boundary.
                }
            }
        }
    }
    private static array $cache = [];

    public static function invalidate(): void
    {
        self::$cache = [];
    }

    public static function catalogue(): array
    {
        $key = get_current_blog_id();
        if (isset(self::$cache[$key])) {
            if (self::$cache[$key] instanceof \Throwable) {
                throw new InvalidArgumentException(self::$cache[$key]->getMessage()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception is internal validation data, not HTML output; escape at the rendering boundary.
            }
            return self::$cache[$key];
        }
        try {
            foreach (
                [[Framework::class, 'get_classes', false], [Framework::class, 'get_variables', false],
                [Generated_Inventory::class, 'disabled', true], [Generated_Inventory::class, 'parse_classes', true],
                [Generated_Inventory::class, 'parse_variables', true]] as [$class, $method, $static]
            ) {
                if (!class_exists($class) || !method_exists($class, $method)) {
                    throw new InvalidArgumentException('Required ACSS ownership capability is missing.');
                }
                $reflection = new \ReflectionMethod($class, $method);
                if (!$reflection->isPublic() || $reflection->isStatic() !== $static) {
                    throw new InvalidArgumentException('Unsupported ACSS ownership capability.');
                }
            }
            // The disabled generated filter avoids get_dynamic_css_dir and cache writes.
            // Use the full catalogue, including classes that settings may enable later.
            $catalogue = new Framework(null, null, Generated_Inventory::disabled());
            $classes = array_fill_keys($catalogue->get_classes(), true);
            $variables = array_fill_keys($catalogue->get_variables(), true);
            // Read existing generated assets without ACSS getters that create caches/directories.
            $directory = wp_get_upload_dir()['basedir'] . '/automatic-css/';
            foreach (['automatic.css', 'automatic-variables.css', 'automatic-tokens.css', 'automatic-custom-css.css'] as $file) {
                $path = $directory . $file;
                if (!file_exists($path)) {
                    continue;
                }
                $generated = is_readable($path) ? file_get_contents($path, false, null, 0, 4194305) : false;
                if ($generated === false || strlen($generated) > 4194304) {
                    throw new InvalidArgumentException('Generated ownership source is unreadable or exceeds 4 MiB.');
                }
                $generated = CssValidator::inspectionText($generated);
                $classes += array_fill_keys(Generated_Inventory::parse_classes($generated), true);
                $variables += array_fill_keys(Generated_Inventory::parse_variables($generated), true);
            }

            foreach ([$classes, $variables] as $inventory) {
                foreach (array_keys($inventory) as $name) {
                    if (!is_string($name) || $name === '') {
                        throw new InvalidArgumentException('Unexpected ownership catalogue shape.');
                    }
                }
            }
            return self::$cache[$key] = [$classes, $variables];
        } catch (\Throwable $error) {
            self::$cache[$key] = new InvalidArgumentException('Automatic.css ownership contracts could not be verified. No native style batch was saved.');
            throw self::$cache[$key];
        }
    }
}
