<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Discovery;

/**
 * Minimal evaluator for TCA/FlexForm "displayCond".
 *
 * Supports FIELD conditions (=, !=, <, >, <=, >=, IN, !IN, -, !-, BIT, !BIT, REQ)
 * and nested AND/OR arrays. Everything else (REC, VERSION, USER, HIDE_FOR_NON_ADMINS)
 * is treated as "visible" because it cannot be decided from a variant.
 */
final class DisplayCondition
{
    /**
     * @param callable(string): ?string $lookup returns the current value of a field or null if unknown
     */
    public static function evaluate(mixed $condition, callable $lookup): bool
    {
        if ($condition === null || $condition === '' || $condition === []) {
            return true;
        }

        if (is_array($condition)) {
            foreach ($condition as $operator => $subCondition) {
                $parts = is_array($subCondition) ? $subCondition : [$subCondition];
                switch (strtoupper((string)$operator)) {
                    case 'AND':
                        foreach ($parts as $part) {
                            if (!self::evaluate($part, $lookup)) {
                                return false;
                            }
                        }
                        return true;
                    case 'OR':
                        foreach ($parts as $part) {
                            if (self::evaluate($part, $lookup)) {
                                return true;
                            }
                        }
                        return false;
                    default:
                        // A plain list of conditions is treated like AND.
                        // Evaluate the entry itself – wrapping a string into an array would recurse forever.
                        if (!self::evaluate($subCondition, $lookup)) {
                            return false;
                        }
                }
            }
            return true;
        }

        $parts = explode(':', (string)$condition);
        if (($parts[0] ?? '') !== 'FIELD' || count($parts) < 3) {
            return true;
        }

        $value = $lookup($parts[1]);
        if ($value === null) {
            return true;
        }

        return self::compare($value, $parts[2], implode(':', array_slice($parts, 3)));
    }

    private static function compare(string $value, string $operator, string $operand): bool
    {
        return match ($operator) {
            'REQ' => (strtolower($operand) === 'true') === ($value !== '' && $value !== '0'),
            '=' => $value === $operand,
            '!=' => $value !== $operand,
            '>' => (float)$value > (float)$operand,
            '<' => (float)$value < (float)$operand,
            '>=' => (float)$value >= (float)$operand,
            '<=' => (float)$value <= (float)$operand,
            'IN' => in_array($value, array_map('trim', explode(',', $operand)), true),
            '!IN' => !in_array($value, array_map('trim', explode(',', $operand)), true),
            '-' => self::inRange($value, $operand),
            '!-' => !self::inRange($value, $operand),
            'BIT' => ((int)$value & (int)$operand) > 0,
            '!BIT' => ((int)$value & (int)$operand) === 0,
            default => true,
        };
    }

    private static function inRange(string $value, string $operand): bool
    {
        [$min, $max] = array_pad(explode('-', $operand, 2), 2, $operand);
        return (float)$value >= (float)$min && (float)$value <= (float)$max;
    }
}
