<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\PostgreSql\Lowering;

use function count;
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
        if ($declaredType === null || trim($declaredType, " \n\r\t\v\x00") === '') {
            return TypeHint::unknown();
        }
        $normalized = strtolower(trim($declaredType, " \n\r\t\v\x00"));
        $base = preg_replace('/\s*\([^)]*\)/', '', $normalized) ?? $normalized;
        $base = trim(preg_replace('/\s+/', ' ', $base) ?? $base, " \n\r\t\v\x00");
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
        if ($declaredType === null || trim($declaredType, " \n\r\t\v\x00") === '') {
            return false;
        }
        $base = strtolower(trim($declaredType, " \n\r\t\v\x00"));

        return in_array($base, ['smallserial', 'serial2', 'serial', 'serial4', 'bigserial', 'serial8'], true);
    }

    /**
     * Reads the type name of a `Typename` CST node: tokens keep their text, and a
     * word is separated by one space from a word, `)` or `]` before it. Nothing is
     * written before `(`, `)`, `,`, `[`, `]` or `.`, nor after `(`, `,`, `[` or `.`,
     * however the type was spaced.
     */
    public static function typeText(Node $typeNode): string
    {
        $text = '';
        $spaceAfter = false;
        foreach ($typeNode->tokens() as $token) {
            if ($token->text === '') {
                continue;
            }
            $punctuation = in_array($token->name, ['(', ')', ',', '[', ']', '.'], true);
            $text .= ($spaceAfter && !$punctuation ? ' ' : '') . $token->text;
            $spaceAfter = !$punctuation || $token->name === ')' || $token->name === ']';
        }

        return $text;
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
     * Returns the result type of a call of a `pg_catalog` function, given the types of its arguments.
     *
     * Only functions whose result type is fixed are listed: every overload of the name returns the same type, or,
     * for `upper` and `lower`, which also take ranges, the single argument is text. Any other call is unknown.
     * Source: https://www.postgresql.org/docs/17/functions-string.html, https://www.postgresql.org/docs/17/functions-math.html,
     * https://www.postgresql.org/docs/17/functions-datetime.html, https://www.postgresql.org/docs/17/functions-json.html,
     * https://www.postgresql.org/docs/17/functions-aggregate.html, https://www.postgresql.org/docs/17/functions-window.html.
     *
     * @param list<TypeHint> $args
     */
    public static function fromFunctionCall(string $name, array $args): TypeHint
    {
        if ($name === 'upper' || $name === 'lower') {
            return count($args) === 1 && $args[0]->category === TypeCategory::Text ? self::fromDeclaredType('text') : TypeHint::unknown();
        }
        $type = match ($name) {
            'initcap', 'replace', 'repeat', 'lpad', 'rpad', 'left', 'right', 'concat', 'concat_ws', 'format', 'md5', 'to_char',
            'split_part', 'translate', 'quote_ident', 'quote_literal', 'quote_nullable', 'chr', 'version' => 'text',
            'current_database', 'current_schema' => 'name',
            'length', 'char_length', 'character_length', 'octet_length', 'bit_length', 'strpos', 'ascii', 'ntile' => 'integer',
            'row_number', 'rank', 'dense_rank' => 'bigint',
            'random', 'pi', 'percent_rank', 'cume_dist' => 'double precision',
            'now', 'clock_timestamp', 'statement_timestamp', 'transaction_timestamp', 'to_timestamp' => 'timestamp with time zone',
            'to_date' => 'date',
            'to_json', 'row_to_json', 'array_to_json', 'json_build_object', 'json_build_array', 'json_agg', 'json_object_agg' => 'json',
            'to_jsonb', 'jsonb_build_object', 'jsonb_build_array', 'jsonb_agg', 'jsonb_object_agg' => 'jsonb',
            'bool_and', 'bool_or', 'every' => 'boolean',
            'gen_random_uuid' => 'uuid',
            default => null,
        };

        return $type !== null ? self::fromDeclaredType($type) : TypeHint::unknown();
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
