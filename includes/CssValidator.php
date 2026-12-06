<?php

declare(strict_types=1);

namespace EtchWpMcp;

use InvalidArgumentException;

/** Non-normalizing CSS structural/security validation, not a browser support oracle. */
final class CssValidator
{
    public static function validate(string $css, bool $declarations = false): void
    {
        if (strlen($css) > 262144 || !preg_match('//u', $css) || preg_match('/[\x00-\x08\x0b\x0e-\x1f]/', $css)) {
            throw new InvalidArgumentException('CSS must be valid UTF-8, without control characters, and at most 256 KiB.');
        }
        if (str_contains($css, '</') || str_contains($css, '<?')) {
            throw new InvalidArgumentException('CSS cannot contain HTML closing tags or PHP opening sequences.');
        }
        self::structure($css, $declarations);
        // Decode escapes only for inspection. Persist the original bytes unchanged.
        $decoded = self::inspectionText($css);
        if (preg_match('/(?:expression\s*\(|(?:-moz-binding|behavior)\s*:|(?:javascript|vbscript|file|filesystem)\s*:)/i', $decoded)) {
            throw new InvalidArgumentException('Executable CSS constructs and unsafe URL schemes are not supported.');
        }
        preg_match_all('/url\s*\(\s*(?:"([^"]*)"|\'([^\']*)\'|([^)]*))\s*\)|@import\s+["\']([^"\']*)["\']/i', $decoded, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $url = trim($match[1] ?: ($match[2] ?? '') ?: ($match[3] ?? '') ?: ($match[4] ?? ''));
            if (preg_match('/\A([a-z][a-z0-9+.-]*):/i', $url, $scheme)) {
                if (in_array(strtolower($scheme[1]), ['http', 'https'], true)) {
                    continue;
                }
                if (preg_match('~\Adata:(?:image/(?:png|gif|jpeg|webp|avif)|font/(?:woff2?|ttf|otf));base64,[a-z0-9+/=]+\z~i', $url)) {
                    continue;
                }
                throw new InvalidArgumentException('CSS URLs support HTTP(S), relative URLs and base64 raster images/fonts only.');
            }
        }
    }

    /** Decode for security/ownership inspection only; never used as persisted CSS. */
    public static function inspectionText(string $css): string
    {
        $css = preg_replace('/\\\\(?:\r\n|[\r\n\f])/', '', $css);
        $decoded = preg_replace_callback('/\\\\([0-9a-fA-F]{1,6})(?:\r\n|[\t\n\r\f ])?|\\\\([^\r\n\f])/u', static function (array $m): string {
            return isset($m[1]) && $m[1] !== '' ? html_entity_decode('&#' . hexdec($m[1]) . ';', ENT_QUOTES, 'UTF-8') : $m[2];
        }, $css);
        $decoded = preg_replace('~/\*.*?\*/~s', '', $decoded);
        $decoded = preg_replace('/[\x00-\x1f\x7f]/', '', $decoded);
        $decoded = preg_replace('/ +/', ' ', $decoded);
        return $decoded;
    }

    public static function selector(string $selector): string
    {
        if ($selector === '' || trim($selector) !== $selector || strlen($selector) > 2048 || preg_match('/[{};\x00-\x1f]|<\//', $selector)) {
            throw new InvalidArgumentException('Supply a nonempty CSS selector, at most 2048 bytes, without rule delimiters.');
        }
        self::structure($selector, true, true);
        if (preg_match('/\A\.[a-zA-Z][a-zA-Z0-9_-]*\z/', $selector)) {
            return 'class';
        }
        if (preg_match('/\A#[a-zA-Z][a-zA-Z0-9_-]*\z/', $selector)) {
            return 'id';
        }
        if (preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]*\z/', $selector)) {
            return 'tag';
        }
        if (preg_match('/:where\(\[data-etch-element=".+"\]\)/', $selector)) {
            return 'element';
        }
        if (preg_match('/\A\[[^]]+\]\z/', $selector)) {
            return 'attribute';
        }
        return 'custom';
    }

    private static function structure(string $css, bool $declarations, bool $selector = false): void
    {
        $stack = [];
        $segment = '';
        $length = strlen($css);
        for ($i = 0; $i < $length; ++$i) {
            $char = $css[$i];
            if ($char === '/' && ($css[$i + 1] ?? '') === '*') {
                $end = strpos($css, '*/', $i + 2);
                if ($end === false) {
                    throw new InvalidArgumentException('Unterminated CSS comment.');
                }
                $i = $end + 1;
                continue;
            }
            if ($char === '\\') {
                if (++$i >= $length) {
                    throw new InvalidArgumentException('Unterminated CSS escape.');
                }
                $segment .= 'x';
                continue;
            }
            if ($char === '"' || $char === "'") {
                $quote = $char;
                $closed = false;
                for (++$i; $i < $length; ++$i) {
                    if ($css[$i] === '\\') {
                        ++$i;
                    } elseif ($css[$i] === $quote) {
                        $closed = true;
                        break;
                    } elseif ($css[$i] === "\n" || $css[$i] === "\r") {
                        throw new InvalidArgumentException('Unescaped newline in CSS string.');
                    }
                }
                if (!$closed) {
                    throw new InvalidArgumentException('Unterminated CSS string.');
                }
                $segment .= '"string"';
                continue;
            }
            $inside = end($stack);
            if (str_contains('([{', $char)) {
                if (count($stack) >= 64) {
                    throw new InvalidArgumentException('CSS nesting exceeds 64 levels.');
                }
                if ($char === '{' && !$selector && $inside !== '(' && $inside !== '[') {
                    if (trim($segment) === '') {
                        throw new InvalidArgumentException('CSS rule has no prelude.');
                    }
                    $segment = '';
                } else {
                    $segment .= $char;
                }
                $stack[] = $char;
            } elseif (str_contains(')]}', $char)) {
                $expected = [')' => '(', ']' => '[', '}' => '{'][$char];
                if (array_pop($stack) !== $expected) {
                    throw new InvalidArgumentException('Unbalanced CSS delimiters.');
                }
                if ($char === '}' && !$selector) {
                    self::statement($segment, true);
                    $segment = '';
                } else {
                    $segment .= $char;
                }
            } elseif ($char === ';' && ($inside === '{' || !$stack) && !$selector) {
                self::statement($segment, $declarations || $inside === '{');
                $segment = '';
            } else {
                $segment .= $char;
            }
        }
        if ($stack) {
            throw new InvalidArgumentException('Unbalanced CSS delimiters.');
        }
        if (!$selector) {
            self::statement($segment, $declarations);
        }
    }

    private static function statement(string $segment, bool $body): void
    {
        $segment = trim($segment);
        if ($segment !== '' && $segment[0] !== '@' && (!$body || !str_contains($segment, ':'))) {
            throw new InvalidArgumentException('Expected a CSS declaration or complete rule.');
        }
    }
}
