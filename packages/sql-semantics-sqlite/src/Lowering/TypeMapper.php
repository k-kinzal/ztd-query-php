<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\Sqlite\Lowering;

use function implode;

use SqlParser\Parser\Node;
use SqlSemantics\Nullability;
use SqlSemantics\TypeCategory;
use SqlSemantics\TypeHint;

use function str_contains;
use function strtoupper;
use function trim;

/**
 * Maps SQLite declared type names and expressions to semantic type hints using SQLite affinity rules.
 *
 * @visibility SqlSemantics\Platform\Sqlite\Lowering
 */
final class TypeMapper
{
    /**
     * Extracts the raw type string from a SQLite `typetoken` node.
     *
     * Given the statement text, the type is its text as written, as SQLite records it: from the first token of
     * the type to the end of the last. Without it, the tokens are joined with single spaces.
     */
    public static function extractRawType(?Node $typeToken, string $sql = ''): ?string
    {
        if ($typeToken === null || $typeToken->children === []) {
            return null;
        }
        $span = $typeToken->span();
        if ($sql !== '' && $span !== null) {
            $raw = substr($sql, $span[0], $span[1] - $span[0]);

            return $raw !== '' ? $raw : null;
        }
        $parts = [];
        foreach ($typeToken->tokens() as $token) {
            if ($token->text !== '') {
                $parts[] = $token->text;
            }
        }
        $raw = trim(implode(' ', $parts), " \n\r\t\v\x00");

        return $raw !== '' ? $raw : null;
    }

    /**
     * Returns the type text SQLite records for a column declared with the given type tokens, or null for none.
     *
     * As in SQLite's sqlite3AddColumn(), a type of 16 or more bytes ending in `ALWAYS` loses it, and then a
     * trailing `GENERATED`: the parser reads those keywords of `GENERATED ALWAYS AS` as part of the type name. A
     * quoted type then loses its quotes, and a type that still starts with a quoted string is that string alone, so
     * `'text' (5)` records `text` and `"x" "real"` records `x`.
     */
    public static function declaredTypeText(string $raw): ?string
    {
        if (strlen($raw) >= 16 && strcasecmp(substr($raw, -6), 'always') === 0) {
            $raw = rtrim(substr($raw, 0, -6), " \n\r\t\v\x00");
            if (strlen($raw) >= 9 && strcasecmp(substr($raw, -9), 'generated') === 0) {
                $raw = rtrim(substr($raw, 0, -9), " \n\r\t\v\x00");
            }
        }
        $raw = self::leadingQuotedString(self::dequoteDeclaredType($raw));

        return $raw !== '' ? $raw : null;
    }

    /**
     * Returns the quoted string a type starts with, unquoted, or the type unchanged when it does not start with one.
     *
     * Like SQLite's sqlite3Dequote(), which sqlite3AddColumn() applies to the type it records: the text after the
     * closing quote is dropped, a doubled quote stands for one, and `[` is closed by `]`. A string without its
     * closing quote runs to the end of the type.
     *
     * @see https://github.com/sqlite/sqlite/blob/version-3.47.2/src/build.c
     */
    public static function leadingQuotedString(string $raw): string
    {
        $quote = ['"' => '"', "'" => "'", '`' => '`', '[' => ']'][$raw[0] ?? ''] ?? null;
        if ($quote === null) {
            return $raw;
        }
        $value = '';
        for ($i = 1, $length = strlen($raw); $i < $length; $i++) {
            if ($raw[$i] !== $quote) {
                $value .= $raw[$i];
            } elseif (($raw[$i + 1] ?? '') === $quote) {
                $value .= $quote;
                $i++;
            } else {
                break;
            }
        }

        return $value;
    }

    /**
     * Removes the quotes around a declared column type, as SQLite does before it records the type.
     *
     * Like SQLite's sqlite3DequoteToken(), only a type of three or more bytes that starts with a quote character
     * and holds no other quote character loses its first and last byte.
     */
    public static function dequoteDeclaredType(string $raw): string
    {
        if (strlen($raw) < 3 || !in_array($raw[0], ['"', "'", '`', '['], true)) {
            return $raw;
        }
        $inner = substr($raw, 1, -1);

        return strpbrk($inner, "\"'`[") === false ? $inner : $raw;
    }

    /**
     * Classifies a SQLite column type name into a `TypeHint` per SQLite 3.x type affinity rules.
     */
    public static function fromDeclaredType(?string $raw): TypeHint
    {
        if ($raw === null || trim($raw, " \n\r\t\v\x00") === '') {
            return TypeHint::unknown();
        }
        $parsed = TypeHint::fromDeclaredType($raw);
        $upper = strtoupper($raw);
        $category = TypeCategory::Numeric;
        if (str_contains($upper, 'INT')) {
            $category = TypeCategory::Integer;
        } elseif (str_contains($upper, 'CHAR') || str_contains($upper, 'CLOB') || str_contains($upper, 'TEXT')) {
            $category = TypeCategory::Text;
        } elseif (str_contains($upper, 'BLOB')) {
            $category = TypeCategory::Blob;
        } elseif (str_contains($upper, 'REAL') || str_contains($upper, 'FLOA') || str_contains($upper, 'DOUB')) {
            $category = TypeCategory::Float;
        }

        return new TypeHint(
            $category,
            $raw,
            $parsed->length,
            $parsed->precision,
            $parsed->scale,
            $parsed->unsigned,
            $parsed->enumValues,
        );
    }

    private const FUNCTION_SIGNATURES = [
        'COUNT' => [TypeCategory::Integer, Nullability::NonNull],
        'ROW_NUMBER' => [TypeCategory::Integer, Nullability::NonNull],
        'RANK' => [TypeCategory::Integer, Nullability::NonNull],
        'DENSE_RANK' => [TypeCategory::Integer, Nullability::NonNull],
        'LENGTH' => [TypeCategory::Integer, Nullability::Nullable],
        'OCTET_LENGTH' => [TypeCategory::Integer, Nullability::Nullable],
        'INSTR' => [TypeCategory::Integer, Nullability::Nullable],
        'UNICODE' => [TypeCategory::Integer, Nullability::Nullable],
        'TOTAL' => [TypeCategory::Float, Nullability::NonNull],
        'AVG' => [TypeCategory::Float, Nullability::Nullable],
        'TYPEOF' => [TypeCategory::Text, Nullability::NonNull],
        'LOWER' => [TypeCategory::Text, Nullability::Nullable],
        'UPPER' => [TypeCategory::Text, Nullability::Nullable],
        'SUBSTR' => [TypeCategory::Text, Nullability::Nullable],
        'SUBSTRING' => [TypeCategory::Text, Nullability::Nullable],
        'TRIM' => [TypeCategory::Text, Nullability::Nullable],
        'LTRIM' => [TypeCategory::Text, Nullability::Nullable],
        'RTRIM' => [TypeCategory::Text, Nullability::Nullable],
        'REPLACE' => [TypeCategory::Text, Nullability::Nullable],
        'GROUP_CONCAT' => [TypeCategory::Text, Nullability::Nullable],
        'PRINTF' => [TypeCategory::Text, Nullability::Nullable],
        'FORMAT' => [TypeCategory::Text, Nullability::Nullable],
        'HEX' => [TypeCategory::Text, Nullability::Nullable],
        'QUOTE' => [TypeCategory::Text, Nullability::Nullable],
    ];

    /**
     * Infers the type and nullability of a SQLite built-in function call from its name.
     *
     * @param list<array{TypeHint, Nullability}> $argTypes
     * @return array{TypeHint, Nullability}
     */
    public static function forFunction(string $functionName, array $argTypes): array
    {
        $upper = strtoupper($functionName);
        if (isset(self::FUNCTION_SIGNATURES[$upper])) {
            [$category, $nullability] = self::FUNCTION_SIGNATURES[$upper];

            return [new TypeHint($category), $nullability];
        }
        if ($upper === 'SUM' || $upper === 'ABS') {
            return [$argTypes !== [] ? $argTypes[0][0] : new TypeHint(TypeCategory::Numeric), Nullability::Nullable];
        }
        if ($upper === 'COALESCE' || $upper === 'IFNULL') {
            return self::forCoalesce($argTypes);
        }

        return [TypeHint::unknown(), Nullability::Unknown];
    }

    /**
     * Combines argument types for `COALESCE` / `IFNULL`.
     *
     * @param list<array{TypeHint, Nullability}> $argTypes
     * @return array{TypeHint, Nullability}
     */
    public static function forCoalesce(array $argTypes): array
    {
        $type = TypeHint::unknown();
        $hasNonNull = false;
        foreach ($argTypes as [$argType, $argNull]) {
            if ($type->category === TypeCategory::Unknown && $argType->category !== TypeCategory::Unknown) {
                $type = $argType;
            }
            if ($argNull === Nullability::NonNull) {
                $hasNonNull = true;
            }
        }

        return [$type, $hasNonNull ? Nullability::NonNull : Nullability::Nullable];
    }
}
