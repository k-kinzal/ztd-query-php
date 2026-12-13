<?php

declare(strict_types=1);

namespace SqlFixture\Platform\PostgreSql\Schema;

use SqlFixture\Schema\TypeShape;
use SqlParser\Lexer\Token;
use SqlParser\Parser\Node;
use SqlSemantics\TypeHint;

/**
 * Reads the type of a column from the `Typename` node of its definition.
 *
 * The type is named by the words of the type as written, in upper case and without its modifiers: `varchar(20)`
 * is `VARCHAR`, `timestamp(3) with time zone` is `TIMESTAMP WITH TIME ZONE`, and the fields of an interval are
 * left out, so `interval day to second` is `INTERVAL`. An array type carries the `_ARRAY` suffix, however its
 * bounds are written. The serial pseudo-types name the integer type PostgreSQL creates the column with. Lengths,
 * precisions and scales are the ones the analysis read, and a numeric precision without a scale has scale 0.
 *
 * @see https://github.com/postgres/postgres/blob/REL_17_2/src/backend/parser/gram.y
 * @see https://www.postgresql.org/docs/17/datatype-numeric.html#DATATYPE-SERIAL
 * @visibility root
 */
final class TypeDeclaration
{
    /**
     * The integer type each serial pseudo-type creates its column with.
     */
    public const SERIAL_TYPES = [
        'SMALLSERIAL' => 'SMALLINT',
        'SERIAL2' => 'SMALLINT',
        'SERIAL' => 'INTEGER',
        'SERIAL4' => 'INTEGER',
        'BIGSERIAL' => 'BIGINT',
        'SERIAL8' => 'BIGINT',
    ];

    /**
     * The types whose single modifier is a precision, with a scale of 0.
     */
    public const DECIMAL_TYPES = ['DECIMAL', 'NUMERIC', 'DEC'];

    /**
     * Interprets the type of a column from its `Typename` node and the type the analysis read.
     */
    public function parse(Node $typename, TypeHint $hint): TypeShape
    {
        $name = $this->name($typename);
        $serial = self::SERIAL_TYPES[$name] ?? null;
        if ($serial !== null) {
            return new TypeShape($serial, autoIncrement: true);
        }

        $scale = $hint->scale;
        if ($hint->precision !== null && $scale === null && in_array($name, self::DECIMAL_TYPES, true)) {
            $scale = 0;
        }
        if ($this->isArray($typename)) {
            $name .= '_ARRAY';
        }

        return new TypeShape($name, $hint->length, $hint->precision, $scale);
    }

    /**
     * Names the type by its words, in upper case, without modifiers, array bounds or interval fields.
     */
    public function name(Node $typename): string
    {
        $simple = null;
        foreach ($typename->children as $child) {
            if ($child instanceof Node && $child->name === 'SimpleTypename') {
                $simple = $child;
                break;
            }
        }
        $words = [];
        $depth = 0;
        foreach ($simple === null ? [] : $this->tokens($simple) as $token) {
            if ($token->name === '(') {
                $depth++;
            } elseif ($token->name === ')') {
                $depth--;
            } elseif ($depth === 0) {
                $words[] = strtoupper($token->text);
            }
        }
        return str_replace(' . ', '.', implode(' ', $words));
    }

    /**
     * Recognizes an array type, written with bounds such as `int[]` or with the ARRAY keyword.
     */
    public function isArray(Node $typename): bool
    {
        foreach ($typename->children as $child) {
            if ($child instanceof Token && $child->name === 'ARRAY') {
                return true;
            }
            if ($child instanceof Node && $child->name === 'opt_array_bounds' && !$child->isEmpty()) {
                return true;
            }
        }
        return false;
    }

    /**
     * Lists the tokens of the type, leaving out the fields of an interval.
     *
     * @return list<Token>
     */
    public function tokens(Node $node): array
    {
        $tokens = [];
        foreach ($node->children as $child) {
            if ($child instanceof Token) {
                $tokens[] = $child;
            } elseif ($child->name !== 'opt_interval') {
                array_push($tokens, ...$this->tokens($child));
            }
        }
        return $tokens;
    }
}
