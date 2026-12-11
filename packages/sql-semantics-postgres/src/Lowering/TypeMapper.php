<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\PostgreSql\Lowering;

use function implode;
use function in_array;
use function preg_replace;

use SqlParser\Parser\Node;
use SqlSemantics\TypeCategory;
use SqlSemantics\TypeHint;

use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strtolower;
use function trim;

/**
 * Maps PostgreSQL declared type names and literal tokens to canonical TypeHints and system column lists.
 *
 * @visibility SqlSemantics\Platform\PostgreSql\Lowering
 */
final class TypeMapper
{
    /**
     * Implicit PostgreSQL system column names present on base tables and materialized views.
     *
     * @var list<string>
     */
    public const SYSTEM_COLUMNS = ['tableoid', 'xmin', 'cmin', 'xmax', 'cmax', 'ctid'];

    /**
     * Maps a PostgreSQL declared type string to a canonical TypeHint, preserving length/precision/scale modifiers.
     */
    public static function fromDeclaredType(?string $declaredType): TypeHint
    {
        if ($declaredType === null || trim($declaredType) === '') {
            return TypeHint::unknown();
        }
        $normalized = strtolower(trim($declaredType));
        $base = preg_replace('/\s*\([^)]*\)/', '', $normalized) ?? $normalized;
        $base = trim(preg_replace('/\s+/', ' ', $base) ?? $base);
        $parsed = TypeHint::fromDeclaredType($declaredType);
        if (str_ends_with($base, '[]') || str_ends_with($base, '[ ]') || str_contains($base, ' array')) {
            return new TypeHint(TypeCategory::Text, $declaredType, $parsed->length, $parsed->precision, $parsed->scale, $parsed->unsigned, $parsed->enumValues);
        }

        return new TypeHint(self::classifyBase($base), $declaredType, $parsed->length, $parsed->precision, $parsed->scale, $parsed->unsigned, $parsed->enumValues);
    }

    /**
     * Reports whether a declared PostgreSQL type is a pseudo-type SERIAL variant (`serial`, `smallserial`, `bigserial`, `serial2`, `serial4`, `serial8`).
     */
    public static function isSerialType(?string $declaredType): bool
    {
        if ($declaredType === null || trim($declaredType) === '') {
            return false;
        }
        $base = strtolower(trim($declaredType));

        return in_array($base, ['smallserial', 'serial2', 'serial', 'serial4', 'bigserial', 'serial8'], true);
    }

    /**
     * Extracts a normalized PostgreSQL type name string from a `Typename` CST node.
     */
    public static function typeText(Node $typeNode): string
    {
        $parts = [];
        foreach ($typeNode->tokens() as $token) {
            $parts[] = $token->text;
        }

        return trim(implode(' ', $parts));
    }

    /**
     * Infers a TypeHint from an `AexprConst` CST node.
     */
    public static function fromConstNode(Node $constNode): TypeHint
    {
        $tokens = $constNode->tokens();
        if ($tokens === []) {
            return TypeHint::unknown();
        }

        return match ($tokens[0]->name) {
            'ICONST' => new TypeHint(TypeCategory::Integer),
            'FCONST' => new TypeHint(TypeCategory::Numeric),
            'SCONST', 'BCONST', 'XCONST' => new TypeHint(TypeCategory::Text),
            'TRUE_P', 'FALSE_P' => new TypeHint(TypeCategory::Boolean),
            'NULL_P' => new TypeHint(TypeCategory::Null),
            default => TypeHint::unknown(),
        };
    }

    /**
     * Returns the TypeHint for a PostgreSQL system column name.
     */
    public static function systemColumnType(string $name): TypeHint
    {
        return match ($name) {
            'tableoid' => new TypeHint(TypeCategory::Integer, 'oid'),
            'xmin', 'xmax' => new TypeHint(TypeCategory::Integer, 'xid'),
            'cmin', 'cmax' => new TypeHint(TypeCategory::Integer, 'cid'),
            'ctid' => new TypeHint(TypeCategory::Text, 'tid'),
            default => TypeHint::unknown(),
        };
    }

    /**
     * Classifies a normalized base PostgreSQL type name into a canonical `TypeCategory`.
     */
    public static function classifyBase(string $base): TypeCategory
    {
        if (in_array($base, ['smallint', 'int2', 'integer', 'int', 'int4', 'bigint', 'int8', 'smallserial', 'serial2', 'serial', 'serial4', 'bigserial', 'serial8', 'oid', 'xid', 'cid', 'xid8'], true)) {
            return TypeCategory::Integer;
        }
        if (in_array($base, ['real', 'float4', 'double precision', 'float8', 'float'], true)) {
            return TypeCategory::Float;
        }
        if ($base === 'numeric' || $base === 'decimal' || $base === 'money') {
            return TypeCategory::Numeric;
        }
        if ($base === 'boolean' || $base === 'bool') {
            return TypeCategory::Boolean;
        }
        if ($base === 'bytea') {
            return TypeCategory::Blob;
        }
        if ($base === 'json' || $base === 'jsonb') {
            return TypeCategory::Json;
        }
        if (str_starts_with($base, 'timestamp') || str_starts_with($base, 'time') || $base === 'date' || str_starts_with($base, 'interval')) {
            return TypeCategory::DateTime;
        }
        if (in_array($base, ['text', 'varchar', 'character varying', 'char', 'character', 'bpchar', 'name', 'uuid', 'xml', 'citext', 'inet', 'cidr', 'macaddr', 'macaddr8', 'tid', 'bit', 'bit varying', 'varbit'], true)) {
            return TypeCategory::Text;
        }

        return TypeCategory::Unknown;
    }
}
