<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\PostgreSql\Lowering;

use function array_filter;
use function array_values;
use function count;

use SqlParser\Lexer\Token;
use SqlParser\Parser\Node;
use SqlSemantics\Overlay\QualifiedName;
use SqlSemantics\Overlay\Span;

use function str_replace;
use function strlen;
use function strtolower;
use function substr;

/**
 * Decodes PostgreSQL identifiers, qualified names, and CST source spans.
 *
 * Unquoted PostgreSQL identifiers fold to lowercase; double-quoted identifiers preserve case.
 *
 * @visibility SqlSemantics\Platform\PostgreSql\Lowering
 */
final class NameCodec
{
    /**
     * Normalizes a PostgreSQL identifier token: double-quoted preserves case; unquoted folds to lowercase.
     */
    public static function unquote(string $raw): string
    {
        $len = strlen($raw);
        if ($len >= 2 && $raw[0] === '"' && $raw[$len - 1] === '"') {
            return str_replace('""', '"', substr($raw, 1, -1));
        }

        return strtolower($raw);
    }

    /**
     * Extracts the normalized identifier text from a CST node or token.
     */
    public static function extractName(Node|Token $element): string
    {
        if ($element instanceof Token) {
            return self::unquote($element->text);
        }
        $tokens = $element->tokens();
        if ($tokens === []) {
            return '';
        }

        return self::unquote($tokens[0]->text);
    }

    /**
     * Computes the exact byte span of a CST node or token.
     */
    public static function spanOf(Node|Token $element): Span
    {
        if ($element instanceof Token) {
            return new Span($element->offset, $element->end());
        }
        $span = $element->span();
        if ($span === null) {
            return new Span(0, 0);
        }

        return new Span($span[0], $span[1]);
    }

    /**
     * Extracts a `QualifiedName` from a PostgreSQL `qualified_name`, `any_name`, or `relation_expr` node.
     */
    public static function qualifiedName(Node $node): QualifiedName
    {
        $parts = self::dottedParts($node);
        if ($parts === []) {
            return new QualifiedName(null, '');
        }
        if (count($parts) === 1) {
            return new QualifiedName(null, $parts[0]);
        }

        return new QualifiedName($parts[count($parts) - 2], $parts[count($parts) - 1]);
    }

    /**
     * Extracts dotted identifier parts from `qualified_name`, `any_name`, `relation_expr`, or `columnref`.
     *
     * @return list<string>
     */
    public static function dottedParts(Node $node): array
    {
        $parts = [];
        foreach ($node->tokens() as $token) {
            if ($token->text === '' || $token->text === '.' || $token->text === '*' || $token->name === 'ONLY' || $token->text === '(' || $token->text === ')') {
                continue;
            }
            $parts[] = self::unquote($token->text);
        }

        return $parts;
    }

    /**
     * Returns the first direct child `Node` with the given nonterminal name, or null.
     */
    public static function childNode(Node $parent, string $name): ?Node
    {
        foreach ($parent->children as $child) {
            if ($child instanceof Node && $child->name === $name) {
                return $child;
            }
        }

        return null;
    }

    /**
     * Returns all direct child `Node`s matching the given nonterminal name.
     *
     * @return list<Node>
     */
    public static function childNodes(Node $parent, string $name): array
    {
        return array_values(array_filter(
            $parent->children,
            static fn (Node|Token $child): bool => $child instanceof Node && $child->name === $name,
        ));
    }

    /**
     * Reports whether a direct child token has the given token symbol name.
     */
    public static function hasToken(Node $parent, string $tokenName): bool
    {
        foreach ($parent->children as $child) {
            if ($child instanceof Token && $child->name === $tokenName) {
                return true;
            }
        }

        return false;
    }

    /**
     * Reports whether any token inside `$node` has the given token symbol name.
     */
    public static function containsToken(Node $node, string $tokenName): bool
    {
        foreach ($node->tokens() as $token) {
            if ($token->name === $tokenName) {
                return true;
            }
        }

        return false;
    }
}
