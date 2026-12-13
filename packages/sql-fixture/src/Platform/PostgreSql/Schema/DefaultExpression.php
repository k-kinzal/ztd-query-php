<?php

declare(strict_types=1);

namespace SqlFixture\Platform\PostgreSql\Schema;

use SqlParser\Lexer\Token;
use SqlParser\Parser\Node;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Span;

/**
 * Interprets the DEFAULT of a column from the `b_expr` node of its expression.
 *
 * A constant is read as its value: a string, a number, TRUE, FALSE or NULL, under any number of parentheses, signs
 * and casts, so `'x'::character varying` is `x` and `-(1)` is -1. A string is read when it is a standard or a
 * dollar-quoted string. Any other expression, such as `now()` or an escape string, is kept as the SQL text the
 * analysis read.
 *
 * @see https://www.postgresql.org/docs/17/sql-syntax-lexical.html#SQL-SYNTAX-CONSTANTS
 * @visibility root
 */
final class DefaultExpression
{
    /**
     * The prefixes of the non-decimal integers and their bases.
     */
    private const INTEGER_BASES = ['0x' => 16, '0o' => 8, '0b' => 2];

    /**
     * Interprets the column's DEFAULT, or null when it has none.
     */
    public function extractDefault(Node $tree, ColumnDeclaration $column): int|float|bool|string|null
    {
        if ($column->defaultExpression === null || $column->defaultSpan === null) {
            return null;
        }
        $expression = $this->expressionAt($tree, $column->defaultSpan);
        $constant = $expression === null ? null : $this->constant($expression->children);

        return $constant === null ? $column->defaultExpression : $constant[0];
    }

    /**
     * Reads the children of an expression as a constant, wrapped in a list so that NULL differs from no constant.
     *
     * @param list<Node|Token> $children
     * @return array{int|float|bool|string|null}|null
     */
    public function constant(array $children): ?array
    {
        $children = array_values(array_filter($children, static fn (Node|Token $child): bool => !($child instanceof Node && $child->isEmpty())));
        [$first, $second, $third] = $children + [null, null, null];

        return match (true) {
            count($children) === 1 && $first instanceof Node => $this->constant($first->children),
            count($children) === 1 && $first instanceof Token => $this->token($first),
            count($children) === 3 && $first instanceof Node && $second instanceof Token && $second->name === 'TYPECAST' => $this->constant($first->children),
            count($children) === 3 && $first instanceof Token && $first->name === '(' && $second instanceof Node => $this->constant($second->children),
            count($children) === 2 && $first instanceof Token && in_array($first->name, ['-', '+'], true) && $second instanceof Node => $this->signed($first->name, $this->constant($second->children)),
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
            'ICONST' => [$this->integer(str_replace('_', '', $token->text))],
            'FCONST' => [(float) str_replace('_', '', $token->text)],
            'TRUE_P' => [true],
            'FALSE_P' => [false],
            'NULL_P' => [null],
            'SCONST' => $this->string($token->text),
            default => null,
        };
    }

    /**
     * Reads a standard string, with its doubled quotes, or a dollar-quoted string.
     *
     * @return array{string}|null
     */
    public function string(string $text): ?array
    {
        if (str_starts_with($text, "'")) {
            return [str_replace("''", "'", substr($text, 1, -1))];
        }
        if (str_starts_with($text, '$')) {
            $tag = substr($text, 0, (int) strpos($text, '$', 1) + 1);
            return [substr($text, strlen($tag), -strlen($tag))];
        }
        return null;
    }

    /**
     * Reads a decimal, hexadecimal, octal or binary integer.
     */
    public function integer(string $digits): int
    {
        $base = self::INTEGER_BASES[strtolower(substr($digits, 0, 2))] ?? null;

        return $base === null ? (int) $digits : intval(substr($digits, 2), $base);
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
        return [$sign === '-' ? -$value : $value];
    }

    /**
     * Finds the outermost `b_expr` node that spans the expression.
     */
    public function expressionAt(Node $tree, Span $span): ?Node
    {
        foreach ($tree->find('b_expr') as $node) {
            $range = $node->span();
            if ($range !== null && $range[0] === $span->start && $range[1] === $span->end) {
                return $node;
            }
        }
        return null;
    }
}
