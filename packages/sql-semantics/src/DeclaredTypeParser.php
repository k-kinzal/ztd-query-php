<?php

declare(strict_types=1);

namespace SqlSemantics;

/**
 * Extracts structural modifiers (length, precision, scale, unsigned, ENUM/SET values) from a declared SQL type string.
 *
 * @visibility namespace
 */
final class DeclaredTypeParser
{
    /**
     * Parses a raw declared SQL type string into a structured TypeHint.
     *
     * @param string $declared         Raw trimmed SQL type declaration.
     * @param bool   $backslashEscapes Whether backslash introduces escapes inside quoted ENUM/SET literals.
     * @return TypeHint Parsed type hint.
     */
    public static function parse(string $declared, bool $backslashEscapes = true): TypeHint
    {
        $upper = strtoupper($declared);
        $category = TypeCategory::fromUpperType($upper);
        $unsigned = preg_match('/\bUNSIGNED\b/', $upper) === 1;
        $enumValues = self::extractEnumValues($declared, $upper, $backslashEscapes);
        if ($enumValues !== [] && $category === TypeCategory::Unknown) {
            $category = TypeCategory::Text;
        }
        [$length, $precision, $scale] = $enumValues === []
            ? self::extractNumericParameters($declared, $category)
            : [null, null, null];

        return new TypeHint($category, $declared, $length, $precision, $scale, $unsigned, $enumValues);
    }

    /**
     * Extracts decoded string members from ENUM(...) or SET(...) declarations.
     *
     * @return list<string>
     */
    public static function extractEnumValues(string $declared, string $upper, bool $backslashEscapes = true): array
    {
        if (!str_starts_with($upper, 'ENUM') && !str_starts_with($upper, 'SET')) {
            return [];
        }
        $open = strpos($declared, '(');
        $close = strrpos($declared, ')');
        if ($open === false || $close === false || $close <= $open) {
            return [];
        }
        $inner = substr($declared, $open + 1, $close - $open - 1);
        $len = strlen($inner);
        $values = [];
        $i = 0;
        while ($i < $len) {
            $ch = $inner[$i];
            if ($ch !== "'" && $ch !== '"') {
                ++$i;
                continue;
            }
            [$value, $next] = self::readQuotedLiteral($inner, $i, $backslashEscapes);
            $values[] = $value;
            $i = $next;
        }

        return $values;
    }

    /**
     * Reads one single- or double-quoted SQL literal starting at `$offset`, returning `[decodedValue, nextOffset]`.
     *
     * @return array{string, int}
     */
    public static function readQuotedLiteral(string $source, int $offset, bool $backslashEscapes = true): array
    {
        $quote = $source[$offset];
        $len = strlen($source);
        $i = $offset + 1;
        $buf = '';
        while ($i < $len) {
            $ch = $source[$i];
            if ($backslashEscapes && $ch === '\\' && $i + 1 < $len) {
                $next = $source[$i + 1];
                $buf .= match ($next) {
                    'n' => "\n",
                    'r' => "\r",
                    't' => "\t",
                    '0' => "\0",
                    'b' => "\x08",
                    'Z' => "\x1A",
                    default => $next,
                };
                $i += 2;
                continue;
            }
            if ($ch === $quote) {
                if ($i + 1 < $len && $source[$i + 1] === $quote) {
                    $buf .= $quote;
                    $i += 2;
                    continue;
                }

                return [$buf, $i + 1];
            }
            $buf .= $ch;
            ++$i;
        }

        return [$buf, $len];
    }

    /**
     * Extracts length or precision/scale parameters from parenthesized numeric modifiers.
     *
     * @return array{?int, ?int, ?int}
     */
    public static function extractNumericParameters(string $declared, TypeCategory $category): array
    {
        if (preg_match('/\(\s*(\d+)\s*,\s*(\d+)\s*\)/', $declared, $pair) === 1) {
            return [null, (int) $pair[1], (int) $pair[2]];
        }
        if (preg_match('/\(\s*(\d+)\s*\)/', $declared, $single) === 1) {
            $value = (int) $single[1];
            if ($category === TypeCategory::Numeric || $category === TypeCategory::Float) {
                return [null, $value, null];
            }

            return [$value, null, null];
        }

        return [null, null, null];
    }
}
