<?php

declare(strict_types=1);

namespace SqlFixture\Platform\Sqlite\Schema;

use SqlFixture\Schema\TypeShape;
use SqlParser\Lexer\Token;
use SqlParser\Parser\Node;
use SqlSemantics\TypeHint;

/**
 * Reads the type of a column from the `typetoken` node of its definition.
 *
 * The type is named by the type SQLite records for the column, in upper case and without the numbers in
 * parentheses, so `unsigned big int` is `UNSIGNED BIG INT` and `VARCHAR(30)` is `VARCHAR`: SQLite chooses the
 * affinity of a column from these words. A type written before `GENERATED ALWAYS AS` does not take in those
 * keywords, and a column written without a type is named `BLOB`, the affinity SQLite gives it. Lengths,
 * precisions and scales are the ones the analysis read.
 *
 * @see https://www.sqlite.org/datatype3.html#determination_of_column_affinity
 * @visibility root
 */
final class TypeDeclaration
{
    /**
     * The type a column written without a type is named by.
     */
    public const UNTYPED = 'BLOB';

    /**
     * Interprets the type of a column from its `columnname` node and the type the analysis read.
     */
    public function parse(Node $definition, TypeHint $hint): TypeShape
    {
        return new TypeShape($this->name($definition, $hint), $hint->length, $hint->precision, $hint->scale);
    }

    /**
     * Names the type, without the numbers in parentheses.
     *
     * A type with numbers in parentheses ends with them, so it is named by the words of its `typename`. A type
     * without them is the type the analysis recorded, which leaves out a trailing `GENERATED ALWAYS`.
     */
    public function name(Node $definition, TypeHint $hint): string
    {
        $typetoken = $definition->find('typetoken')[0] ?? null;
        $parenthesized = false;
        foreach ($typetoken === null ? [] : $typetoken->children as $child) {
            $parenthesized = $parenthesized || ($child instanceof Token && $child->name === 'LP');
        }
        if (!$parenthesized) {
            return $hint->declaredType === null ? self::UNTYPED : strtoupper($hint->declaredType);
        }

        $words = [];
        foreach (($typetoken?->find('typename')[0] ?? null)?->tokens() ?? [] as $token) {
            $words[] = strtoupper($token->text);
        }
        return implode(' ', $words);
    }
}
