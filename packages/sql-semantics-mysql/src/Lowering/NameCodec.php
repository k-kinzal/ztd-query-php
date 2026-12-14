<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Lowering;

use function mb_strtolower;

use SqlParser\Lexer\Token;
use SqlParser\Parser\Node;
use SqlSemantics\QualifiedName;
use SqlSemantics\Span;

/**
 * Decodes MySQL identifiers, qualified table/column names, aliases, and CST children.
 *
 * @visibility SqlSemantics\Platform\MySql
 */
final class NameCodec
{
    /**
     * Computes the source byte span of a CST node or token.
     */
    public static function spanOf(Node|Token $item): Span
    {
        if ($item instanceof Token) {
            return new Span($item->offset, $item->end());
        }
        $tokens = self::tokens($item);
        if ($tokens === []) {
            return new Span(0, 0);
        }

        return new Span($tokens[0]->offset, $tokens[count($tokens) - 1]->end());
    }

    /**
     * Builds a `QualifiedName` from a MySQL `table_ident` or `table_ident_opt_wild` node.
     */
    public static function qualifiedTableName(Node $node): QualifiedName
    {
        [$schema, $table] = self::tableIdent($node);

        return new QualifiedName($schema, $table);
    }
    /**
     * Unquotes a MySQL identifier token (backtick-quoted, double-quoted under ANSI_QUOTES, or single-quoted alias).
     */
    public static function unquote(string $raw): string
    {
        $trimmed = trim($raw, " \n\r\t\v\x00");
        $len = strlen($trimmed);
        if ($len >= 2) {
            $first = $trimmed[0];
            $last = $trimmed[$len - 1];
            if ($first === '`' && $last === '`') {
                return str_replace('``', '`', substr($trimmed, 1, -1));
            }
            if ($first === '"' && $last === '"') {
                return str_replace('""', '"', substr($trimmed, 1, -1));
            }
            if ($first === '\'' && $last === '\'') {
                return str_replace("''", "'", substr($trimmed, 1, -1));
            }
        }

        return $trimmed;
    }

    /**
     * Collects all direct non-trivia Token and Node children of a CST node.
     *
     * @return list<Node|Token>
     */
    public static function children(Node $node): array
    {
        return $node->children;
    }

    /**
     * Finds the first direct child Node with any of the given nonterminal names.
     *
     * @param list<string> $names
     */
    public static function firstChild(Node $node, array $names): ?Node
    {
        foreach ($node->children as $child) {
            if ($child instanceof Node && in_array($child->name, $names, true)) {
                return $child;
            }
        }

        return null;
    }

    /**
     * Collects all direct child Nodes with any of the given nonterminal names.
     *
     * @param list<string> $names
     * @return list<Node>
     */
    public static function directChildren(Node $node, array $names): array
    {
        $found = [];
        foreach ($node->children as $child) {
            if ($child instanceof Node && in_array($child->name, $names, true)) {
                $found[] = $child;
            }
        }

        return $found;
    }

    /**
     * Flattens a left- or right-recursive CST list node into its item nodes in source order.
     *
     * @param list<string> $itemNames
     * @return list<Node>
     */
    public static function flattenList(Node $listNode, array $itemNames): array
    {
        $items = [];
        foreach ($listNode->children as $child) {
            if (!$child instanceof Node) {
                continue;
            }
            if ($child->name === $listNode->name) {
                array_push($items, ...self::flattenList($child, $itemNames));
            } elseif (in_array($child->name, $itemNames, true)) {
                $items[] = $child;
            }
        }

        return $items;
    }

    /**
     * Extracts the leaf tokens of a CST node in source order.
     *
     * @return list<Token>
     */
    public static function tokens(Node $node): array
    {
        $out = [];
        foreach ($node->children as $child) {
            if ($child instanceof Token) {
                $out[] = $child;
            } else {
                array_push($out, ...self::tokens($child));
            }
        }

        return $out;
    }

    /**
     * Concatenates raw leaf token text (excluding leading and trailing trivia/comments).
     */
    public static function tokenText(Node|Token $node): string
    {
        if ($node instanceof Token) {
            return $node->text;
        }
        $text = '';
        foreach (self::tokens($node) as $token) {
            $text .= $token->text;
        }

        return $text;
    }

    /**
     * Unwraps transparent parenthesized subquery wrappers to obtain the inner query body node.
     */
    public static function unwrapQueryBody(Node $node): Node
    {
        $current = $node;
        while (in_array($current->name, ['table_subquery', 'subquery', 'query_expression_parens', 'query_expression_with_opt_locking_clauses', 'select_paren'], true)) {
            $inner = self::firstChild($current, [
                'subquery',
                'query_expression_parens',
                'query_expression_with_opt_locking_clauses',
                'query_expression',
                'query_expression_body',
                'query_primary',
                'query_specification',
                'select',
                'select_init',
                'select_paren',
                'select_init2',
                'select_part2',
                'select_part2_derived',
            ]);
            if ($inner === null) {
                break;
            }
            $current = $inner;
        }

        return $current;
    }

    /**
     * Decodes a single identifier node (`ident`, `IDENT_sys`, `simple_ident`, etc.).
     */
    public static function ident(Node $node): string
    {
        return self::unquote(self::tokenText($node));
    }

    /**
     * Extracts `[schema|null, table]` from a MySQL `table_ident` or `table_ident_opt_wild` node.
     *
     * @return array{0: ?string, 1: string}
     */
    public static function tableIdent(Node $node): array
    {
        $parts = [];
        foreach ($node->children as $child) {
            if ($child instanceof Node && in_array($child->name, ['ident', 'IDENT_sys', 'ident_sys'], true)) {
                $parts[] = self::ident($child);
            }
        }
        if (count($parts) >= 2) {
            return [$parts[0], $parts[1]];
        }
        if (count($parts) === 1) {
            return [null, $parts[0]];
        }
        $raw = explode('.', trim(self::tokenText($node), " \n\r\t\v\x00"));
        if (count($raw) >= 2) {
            return [self::unquote($raw[0]), self::unquote($raw[1])];
        }

        return [null, self::unquote($raw[0])];
    }

    /**
     * Extracts dot-separated identifier parts from `simple_ident`, `simple_ident_q`, `simple_ident_nospvar`, or `table_wild`.
     *
     * @return list<string>
     */
    public static function identParts(Node $node): array
    {
        if ($node->name === 'simple_ident' || $node->name === 'simple_ident_nospvar') {
            $inner = self::firstChild($node, ['simple_ident_q', 'ident']);
            if ($inner !== null) {
                return self::identParts($inner);
            }
        }
        if ($node->name === 'ident') {
            return [self::ident($node)];
        }
        $parts = [];
        foreach ($node->children as $child) {
            if ($child instanceof Node && $child->name === 'ident') {
                $parts[] = self::ident($child);
            }
        }
        if ($parts !== []) {
            return $parts;
        }
        $raw = trim(self::tokenText($node), " \n\r\t\v\x00");

        return $raw === '' ? [] : [self::unquote($raw)];
    }

    /**
     * Extracts an alias name from `select_alias`, `opt_table_alias`, or `table_alias`, or null when empty.
     */
    public static function alias(Node $node): ?string
    {
        $ident = self::firstChild($node, ['ident', 'IDENT_sys', 'TEXT_STRING_sys']);
        if ($ident !== null) {
            return self::ident($ident);
        }
        $tokens = self::tokens($node);
        if ($tokens === []) {
            return null;
        }
        $last = $tokens[count($tokens) - 1];

        return self::unquote($last->text);
    }

    /**
     * Checks whether a CST node contains a specific uppercase keyword token among its direct or nested tokens.
     */
    public static function hasKeyword(Node $node, string $keyword): bool
    {
        $upper = strtoupper($keyword);
        foreach (self::tokens($node) as $token) {
            if (strtoupper($token->text) === $upper) {
                return true;
            }
        }

        return false;
    }

    /**
     * Derives the implicit MySQL output column name from a select expression node.
     */
    public static function implicitColumnName(Node $exprNode): string
    {
        $trimmed = trim($exprNode->toString(), " \n\r\t\v\x00");
        $tokens = self::tokens($exprNode);
        if (count($tokens) === 1) {
            return self::unquote($tokens[0]->text);
        }
        if (count($tokens) === 3 && $tokens[1]->text === '.') {
            return self::unquote($tokens[2]->text);
        }
        if (count($tokens) === 5 && $tokens[1]->text === '.' && $tokens[3]->text === '.') {
            return self::unquote($tokens[4]->text);
        }

        return $trimmed;
    }

    /**
     * Answers the first name that repeats an earlier one, compared as MySQL compares column names (ignoring case), or null.
     *
     * @param list<string> $names
     */
    public static function firstDuplicate(array $names): ?string
    {
        $seen = [];
        foreach ($names as $name) {
            $key = mb_strtolower($name);
            if (isset($seen[$key])) {
                return $name;
            }
            $seen[$key] = true;
        }

        return null;
    }
}
