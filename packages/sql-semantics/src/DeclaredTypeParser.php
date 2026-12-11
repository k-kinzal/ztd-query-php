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
     * @param string $declared Raw trimmed SQL type declaration.
     * @return TypeHint Parsed type hint.
     */
    public static function parse(string $declared): TypeHint
    {
        $upper = strtoupper($declared);
        $category = TypeCategory::fromUpperType($upper);
        $unsigned = preg_match('/\bUNSIGNED\b/', $upper) === 1;
        $enumValues = self::extractEnumValues($declared, $upper);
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
    public static function extractEnumValues(string $declared, string $upper): array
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
        $matches = [];
        if (preg_match_all("/'((?:''|\\\\.|[^'\\\\])*)'|\"((?:\"\"|\\\\.|[^\"\\\\])*)\"/", $inner, $matches, PREG_SET_ORDER) < 1) {
            return [];
        }
        $values = [];
        foreach ($matches as $match) {
            if (str_starts_with($match[0], "'")) {
                $values[] = str_replace(["''", "\\'"], "'", $match[1] ?? '');
            } else {
                $values[] = str_replace(['""', '\\"'], '"', $match[2] ?? '');
            }
        }

        return $values;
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
