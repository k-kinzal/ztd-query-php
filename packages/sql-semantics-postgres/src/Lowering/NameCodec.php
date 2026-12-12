<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\PostgreSql\Lowering;

use function array_filter;
use function array_values;
use function count;
use function hexdec;
use function mb_chr;
use function ord;
use function preg_match;
use function preg_quote;
use function preg_replace_callback;

use SqlParser\Lexer\Token;
use SqlParser\Parser\Node;
use SqlSemantics\QualifiedName;
use SqlSemantics\Span;

use function str_replace;
use function strlen;
use function strtolower;
use function substr;

/**
 * Decodes PostgreSQL identifiers, qualified names, and CST source spans.
 *
 * Unquoted PostgreSQL identifiers fold ASCII letters to lowercase; double-quoted and `U&"..."`
 * identifiers preserve case. All identifiers are truncated to PostgreSQL's 63-byte `NAMEDATALEN - 1`
 * limit at a UTF-8 character boundary.
 *
 * @visibility SqlSemantics\Platform\PostgreSql\Lowering
 */
final class NameCodec
{
    /**
     * Maximum identifier length in bytes enforced by PostgreSQL (`NAMEDATALEN - 1`).
     */
    public const MAX_IDENTIFIER_BYTES = 63;

    /**
     * Normalizes a PostgreSQL identifier token: double-quoted and `U&"..."` preserve case;
     * unquoted folds ASCII to lowercase; all forms truncate to 63 bytes on a UTF-8 boundary.
     */
    public static function unquote(string $raw): string
    {
        $len = strlen($raw);
        if ($len >= 4 && ($raw[0] === 'U' || $raw[0] === 'u') && $raw[1] === '&' && $raw[2] === '"') {
            return self::truncateIdentifier(self::decodeUnicodeIdentifier($raw));
        }
        if ($len >= 2 && $raw[0] === '"' && $raw[$len - 1] === '"') {
            return self::truncateIdentifier(str_replace('""', '"', substr($raw, 1, -1)));
        }

        return self::truncateIdentifier(strtolower($raw));
    }

    /**
     * Truncates an identifier to PostgreSQL's `NAMEDATALEN - 1` (63 bytes) without splitting a UTF-8 character.
     */
    public static function truncateIdentifier(string $ident): string
    {
        if (strlen($ident) <= self::MAX_IDENTIFIER_BYTES) {
            return $ident;
        }
        $limit = self::MAX_IDENTIFIER_BYTES;
        while ($limit > 0 && (ord($ident[$limit]) & 0xC0) === 0x80) {
            --$limit;
        }

        return substr($ident, 0, $limit);
    }

    /**
     * Decodes a PostgreSQL `U&"..." [UESCAPE 'x']` Unicode-escaped quoted identifier.
     */
    public static function decodeUnicodeIdentifier(string $raw): string
    {
        $escape = '\\';
        $body = $raw;
        if (preg_match('/^([Uu]&"(?:[^"]|"")*")\s+[Uu][Ee][Ss][Cc][Aa][Pp][Ee]\s+\'(.)\'$/s', $raw, $m) === 1) {
            $body = $m[1];
            $escape = $m[2];
        }
        $inner = str_replace('""', '"', substr($body, 3, -1));
        $q = preg_quote($escape, '/');
        $pattern = '/' . $q . '(?:' . $q . '|\+([0-9A-Fa-f]{6})|([Dd][89ABab][0-9A-Fa-f]{2})' . $q . '([Dd][C-Fc-f][0-9A-Fa-f]{2})|([0-9A-Fa-f]{4}))/';

        return (string) preg_replace_callback($pattern, static function (array $hit) use ($escape): string {
            if ($hit[0] === $escape . $escape) {
                return $escape;
            }
            if (($hit[1] ?? '') !== '') {
                $cp = (int) hexdec($hit[1]);
            } elseif (($hit[2] ?? '') !== '') {
                $cp = 0x10000 + (((int) hexdec($hit[2]) - 0xD800) << 10) + ((int) hexdec($hit[3] ?? '0') - 0xDC00);
            } else {
                $cp = (int) hexdec($hit[4] ?? '0');
            }

            return $cp > 0 && $cp <= 0x10FFFF && ($cp < 0xD800 || $cp > 0xDFFF) ? mb_chr($cp, 'UTF-8') : '';
        }, $inner);
    }

    /**
     * Unwraps outer `SelectStmt` and `select_with_parens` wrappers to obtain the inner query body node without parentheses.
     */
    public static function unwrapSelectBody(Node $node): Node
    {
        $current = $node;
        while ($current->name === 'SelectStmt' || $current->name === 'select_with_parens') {
            $next = self::childNode($current, 'select_no_parens')
                ?? self::childNode($current, 'select_with_parens')
                ?? self::childNode($current, 'select_clause')
                ?? self::childNode($current, 'simple_select');
            if ($next === null) {
                break;
            }
            $current = $next;
        }

        return $current;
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

    /**
     * Answers the first name that repeats an earlier one, or null; names compare exactly, as PostgreSQL compares identifiers after folding unquoted ones to lower case.
     *
     * @param list<string> $names
     */
    public static function firstDuplicate(array $names): ?string
    {
        $seen = [];
        foreach ($names as $name) {
            if (isset($seen[$name])) {
                return $name;
            }
            $seen[$name] = true;
        }

        return null;
    }
}
