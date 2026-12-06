<?php

declare(strict_types=1);

namespace EtchWpMcp;

use InvalidArgumentException;

/** Canonical native editor/frontend pairs, emitted from an already validated condition tree. */
final class ConditionFormat
{
    public static function pair(array $condition, int $depth = 0): array
    {
        if ($depth > 8 || strlen(wp_json_encode($condition)) > 16384) {
            throw new InvalidArgumentException('Native condition formatting exceeds its depth/size bound.');
        }
        $operator = $condition['operator'] ?? '';
        if (!in_array($operator, ['isTruthy', 'isFalsy', '==', '===', '!=', '!==', '>', '<', '>=', '<=', '&&', '||'], true)) {
            throw new InvalidArgumentException('Unsupported native condition operator.');
        }
        if ($operator === 'isTruthy' && is_array($condition['leftHand'] ?? null)) {
            return self::pair($condition['leftHand'], $depth + 1); // Boolean condition results do not need another truthiness wrapper.
        }
        $logical = in_array($operator, ['&&', '||'], true);
        $unary = in_array($operator, ['isTruthy', 'isFalsy'], true);
        [$left, $leftText] = self::operand($condition['leftHand'] ?? null, $logical || $unary, $unary, $depth);
        $right = null;
        if ($unary) {
            $text = ($operator === 'isFalsy' ? '!' : '') . $leftText;
        } else {
            [$right, $rightText] = self::operand($condition['rightHand'] ?? null, $logical, false, $depth);
            $text = $leftText . ' ' . $operator . ' ' . $rightText;
        }
        if (strlen($text) > 4096) {
            throw new InvalidArgumentException('Native editor condition string exceeds 4096 bytes.');
        }
        return ['condition' => ['operator' => $operator, 'leftHand' => $left, 'rightHand' => $right], 'conditionString' => $text];
    }

    private static function operand(mixed $value, bool $nested, bool $unary, int $depth): array
    {
        if (is_array($value)) {
            if (!$nested) {
                throw new InvalidArgumentException('Native editor comparisons require scalar operands; nested conditions use logical operators.');
            }
            $pair = self::pair($value, $depth + 1);
            $condition = $pair['condition'];
            if (!$unary) {
                $condition = ['operator' => 'isTruthy', 'leftHand' => $condition, 'rightHand' => null];
            }
            return [$condition, '(' . $pair['conditionString'] . ')'];
        }
        if ($value === null) {
            if (!$unary) {
                throw new InvalidArgumentException('Native editor null comparisons lack an unambiguous scalar contract; use explicit supported predicates.');
            }
            return [false, 'false']; // Native null truthiness is false in both editor and renderer.
        }
        if (is_string($value)) {
            $class = \Etch\Blocks\Global\Utilities\DynamicContentProcessor::class;
            if (!is_callable([$class, 'infer_literal'])) {
                throw new InvalidArgumentException('Native pure literal inspection is required for condition formatting.');
            }
            $literal = $class::infer_literal($value);
            if (!empty($literal['resolved'])) {
                $value = $literal['value'];
                if (is_string($value)) {
                    if (preg_match('/\|\||&&|[()\\\\"\r\n]| (?:===|!==|==|!=|<=|>=|<|>) /', $value)) {
                        throw new InvalidArgumentException('This literal contains tokens the native editor parser cannot preserve unambiguously.');
                    }
                    $text = '"' . $value . '"';
                    return [$text, $text]; // Native client wraps resolved string literals in double quotes.
                }
                if (!is_bool($value) && !is_int($value) && !is_float($value)) {
                    throw new InvalidArgumentException('Native editor condition pairs require scalar literals rather than composite literal data.');
                }
            } else {
                return [$value, $value]; // The caller validates this public expression in its actual source context.
            }
        }
        if (!is_bool($value) && !is_int($value) && !is_float($value) || is_float($value) && !is_finite($value) || is_numeric($value) && abs($value) > 9007199254740991) {
            throw new InvalidArgumentException('Use finite native scalar operands within the editor exact-number range.');
        }
        return [$value, wp_json_encode($value)];
    }

    public static function matches(string $text, array $condition): bool
    {
        if (strlen($text) > 4096) {
            return false;
        }
        // Do not parse arbitrary strings: only the canonical format is accepted.
        return trim($text) === self::pair($condition)['conditionString'];
    }
}
