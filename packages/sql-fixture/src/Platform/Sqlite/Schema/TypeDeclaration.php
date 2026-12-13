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
 * keywords, a type that starts with a quoted string is that string alone, as `'text' (5)` is `TEXT`, and a
 * column written without a type is named `BLOB`, the affinity SQLite gives it. Lengths, precisions and scales are
 * the ones the analysis read.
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
     * A type that starts with a quoted string is recorded as that string alone, and a type without numbers in
     * parentheses as written, less a trailing `GENERATED ALWAYS`: both are the type the analysis recorded. Any
     * other type ends with its numbers in parentheses, so it is named by the words of its `typename`.
     */
    public function name(Node $definition, TypeHint $hint): string
    {
        $typetoken = $definition->find('typetoken')[0] ?? null;
        $parenthesized = false;
        foreach ($typetoken === null ? [] : $typetoken->children as $child) {
            $parenthesized = $parenthesized || ($child instanceof Token && $child->name === 'LP');
        }
        $words = ($typetoken?->find('typename')[0] ?? null)?->tokens() ?? [];
        $quoted = $words !== [] && in_array($words[0]->text[0] ?? '', ['"', "'", '`', '['], true);
        if (!$parenthesized || $quoted) {
            return $hint->declaredType === null ? self::UNTYPED : strtoupper($hint->declaredType);
        }

        $names = [];
        foreach ($words as $token) {
            $names[] = strtoupper($token->text);
        }
        return implode(' ', $names);
    }
}
