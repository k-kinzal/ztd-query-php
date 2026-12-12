<?php

declare(strict_types=1);

namespace SqlParser\Parser;

use SqlParser\Lexer\Token;

/**
 * One nonterminal of the syntax tree, named after the grammar rule that built it.
 *
 * The tree is concrete: every token of the SQL text is a leaf, and the
 * nonterminals are those of the official grammar, so a node is named after
 * the rule of the upstream grammar file that built it. The ordinal says
 * which alternative of the rule matched.
 *
 * Nothing of the text is left out. Every token carries the whitespace and
 * comments written before it and the tree carries what follows its last
 * token, so a tree writes back the text it was parsed from, byte for byte.
 *
 * @visibility public
 *
 * @example Reading the text a node covers
 *     $sql = 'SELECT 1';
 *     $select = new \SqlParser\Lexer\Token(3, 'SELECT', 'SELECT', 0);
 *     $one = new \SqlParser\Lexer\Token(7, 'NUM', '1', 7);
 *     $tree = new \SqlParser\Parser\Node('statement', 0, [$select, new \SqlParser\Parser\Node('expr', 2, [$one])]);
 *     $tree->find('expr')[0]->text($sql) // => '1'
 *     $tree->text($sql) // => 'SELECT 1'
 * @example Writing the tree back as the text it was parsed from
 *     $select = new \SqlParser\Lexer\Token(3, 'SELECT', 'SELECT', 0);
 *     $one = new \SqlParser\Lexer\Token(7, 'NUM', '1', 9, '   ');
 *     $tree = new \SqlParser\Parser\Node('statement', 0, [$select, new \SqlParser\Parser\Node('expr', 2, [$one])], ' ');
 *     $tree->toString() // => 'SELECT   1 '
 */
final class Node
{
    /**
     * @param string $name Nonterminal name as the grammar spells it
     * @param int $ordinal Which alternative of the nonterminal matched, counted from zero
     * @param list<Node|Token> $children What the alternative matched, in order
     * @param string $trailing Whitespace and comments written after the last token, which only the root of a tree carries
     */
    public function __construct(
        public readonly string $name,
        public readonly int $ordinal,
        public readonly array $children,
        public readonly string $trailing = '',
    ) {
    }

    /**
     * Reports whether the node matched nothing at all.
     *
     * @return bool True for an empty alternative
     */
    public function isEmpty(): bool
    {
        return $this->children === [];
    }

    /**
     * Answers every token under the node, in text order.
     *
     * @return list<Token> The tokens
     */
    public function tokens(): array
    {
        $tokens = [];
        $pending = [$this];
        while ($pending !== []) {
            $item = array_pop($pending);
            if ($item instanceof Token) {
                $tokens[] = $item;
                continue;
            }
            for ($i = count($item->children) - 1; $i >= 0; $i--) {
                $pending[] = $item->children[$i];
            }
        }

        return $tokens;
    }

    /**
     * Answers the nodes under this one with a given name, this one included, in text order.
     *
     * @param string $name Nonterminal name
     *
     * @return list<Node> The matching nodes
     */
    public function find(string $name): array
    {
        $found = [];
        $pending = [$this];
        while ($pending !== []) {
            $node = array_pop($pending);
            if ($node->name === $name) {
                $found[] = $node;
            }
            for ($i = count($node->children) - 1; $i >= 0; $i--) {
                $child = $node->children[$i];
                if ($child instanceof self) {
                    $pending[] = $child;
                }
            }
        }

        return $found;
    }

    /**
     * Answers the byte range of the text the node covers.
     *
     * @return array{int, int}|null Start offset and end offset, or null for an empty node
     */
    public function span(): ?array
    {
        $first = $this->firstToken();
        $last = $this->lastToken();
        if ($first === null || $last === null) {
            return null;
        }

        return [$first->offset, $last->end()];
    }

    /**
     * Answers the first token under the node.
     *
     * @return Token|null The first token, or null for a node that matched no token
     */
    public function firstToken(): ?Token
    {
        $pending = [$this];
        while ($pending !== []) {
            $item = array_pop($pending);
            if ($item instanceof Token) {
                return $item;
            }
            for ($i = count($item->children) - 1; $i >= 0; $i--) {
                $pending[] = $item->children[$i];
            }
        }

        return null;
    }

    /**
     * Answers the last token under the node.
     *
     * @return Token|null The last token, or null for a node that matched no token
     */
    public function lastToken(): ?Token
    {
        $pending = [$this];
        while ($pending !== []) {
            $item = array_pop($pending);
            if ($item instanceof Token) {
                return $item;
            }
            foreach ($item->children as $child) {
                $pending[] = $child;
            }
        }

        return null;
    }

    /**
     * Answers the SQL text the node covers.
     *
     * @param string $source The SQL text the tree was parsed from
     *
     * @return string The covered text, empty for an empty node
     */
    public function text(string $source): string
    {
        $span = $this->span();

        return $span === null ? '' : substr($source, $span[0], $span[1] - $span[0]);
    }

    /**
     * Writes the node back as the SQL text it was parsed from, trivia included.
     *
     * @return string The text, which for the root of a tree is the whole of what was parsed
     */
    public function toString(): string
    {
        $text = '';
        $pending = [$this];
        while ($pending !== []) {
            $item = array_pop($pending);
            if (is_string($item)) {
                $text .= $item;
                continue;
            }
            if ($item instanceof Token) {
                $text .= $item->toString();
                continue;
            }
            $pending[] = $item->trailing;
            for ($i = count($item->children) - 1; $i >= 0; $i--) {
                $pending[] = $item->children[$i];
            }
        }

        return $text;
    }
}
