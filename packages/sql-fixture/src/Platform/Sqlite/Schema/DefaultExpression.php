<?php

declare(strict_types=1);

namespace SqlFixture\Platform\Sqlite\Schema;

use SqlParser\Lexer\Token;
use SqlParser\Parser\Node;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Span;

/**
 * Interprets the DEFAULT of a column from the `ccons` node that declares it.
 *
 * A constant is read as the value SQLite stores: a string, a number, TRUE, FALSE or NULL, under any number of
 * parentheses and signs. A bare or quoted name is the string it spells, as SQLite reads `DEFAULT abc` and
 * `DEFAULT "abc"`, except TRUE and FALSE. Any other expression, such as CURRENT_TIMESTAMP or a blob, is kept as
 * the SQL text the analysis read.
 *
 * @see https://www.sqlite.org/lang_createtable.html#the_default_clause
 * @visibility root
 */
final class DefaultExpression
{
    /**
     * The characters a quoted name opens with, and those that close it.
     */
    private const QUOTES = ['"' => '"', '`' => '`', '[' => ']'];

    /**
     * Interprets the column's DEFAULT, or null when it has none.
     */
    public function extractDefault(Node $tree, ColumnDeclaration $column): int|float|bool|string|null
    {
        if ($column->defaultExpression === null || $column->defaultSpan === null) {
            return null;
        }
        $constraint = $this->constraintAt($tree, $column->defaultSpan);
        $constant = $constraint === null ? null : $this->constant(array_slice($constraint->children, 1));

        return $constant === null ? $column->defaultExpression : $constant[0];
    }

    /**
     * Reads expression children as a constant, wrapped in a list so that NULL differs from no constant.
     *
     * @param list<Node|Token> $children
     * @return array{int|float|bool|string|null}|null
     */
    public function constant(array $children): ?array
    {
        $children = array_values(array_filter($children, static fn (Node|Token $child): bool => !($child instanceof Node && $child->isEmpty())));
        [$first, $second] = $children + [null, null];

        return match (true) {
            count($children) === 1 && $first instanceof Node => $this->constant($first->children),
            count($children) === 1 && $first instanceof Token => $this->token($first),
            count($children) === 3 && $first instanceof Token && $first->name === 'LP' => $this->constant([$second ?? $first]),
            count($children) === 2 && $first instanceof Token && in_array($first->name, ['MINUS', 'PLUS'], true) && $second !== null => $this->signed($first->name, $this->constant([$second])),
            default => null,
        };
    }

    /**
     * Reads a constant token.
     *
     * @return array{int|float|bool|string|null}|null
     */
    public function token(Token $token): ?array
    {
        return match ($token->name) {
            'INTEGER' => [str_starts_with(strtolower($token->text), '0x') ? (int) hexdec(substr($token->text, 2)) : (int) $token->text],
            'FLOAT' => [(float) $token->text],
            'NULL' => [null],
            'STRING' => [str_replace("''", "'", substr($token->text, 1, -1))],
            'ID', 'INDEXED' => [$this->nameValue($token->text)],
            default => null,
        };
    }

    /**
     * Reads a name as the string it spells, or TRUE and FALSE as booleans.
     */
    public function nameValue(string $text): bool|string
    {
        $close = self::QUOTES[$text[0] ?? ''] ?? null;
        if ($close !== null) {
            return str_replace($close . $close, $close, substr($text, 1, -1));
        }
        return match (strtoupper($text)) {
            'TRUE' => true,
            'FALSE' => false,
            default => $text,
        };
    }

    /**
     * Applies a sign to a numeric constant.
     *
     * @param array{int|float|bool|string|null}|null $constant
     * @return array{int|float}|null
     */
    public function signed(string $sign, ?array $constant): ?array
    {
        $value = $constant[0] ?? null;
        if (!is_int($value) && !is_float($value)) {
            return null;
        }
        return [$sign === 'MINUS' ? -$value : $value];
    }

    /**
     * Finds the `ccons` node whose DEFAULT declares the expression.
     */
    public function constraintAt(Node $tree, Span $span): ?Node
    {
        foreach ($tree->find('ccons') as $node) {
            $range = $node->span();
            $first = $node->children[0] ?? null;
            if ($range !== null && $first instanceof Token && $first->name === 'DEFAULT' && $range[0] <= $span->start && $range[1] >= $span->end) {
                return $node;
            }
        }
        return null;
    }
}
