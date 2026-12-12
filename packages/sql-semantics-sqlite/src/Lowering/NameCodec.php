<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\Sqlite\Lowering;

use function array_filter;
use function array_values;

use Closure;

use function count;

use SqlParser\Lexer\Token;
use SqlParser\Parser\Node;
use SqlSemantics\Platform\Sqlite\Contract\AnalysisException;
use SqlSemantics\QualifiedName;
use SqlSemantics\Span;

use function str_replace;
use function strlen;
use function strtolower;
use function substr;

/**
 * Decodes SQLite identifiers, qualified names, and CST source spans.
 *
 * @visibility SqlSemantics\Platform\Sqlite\Lowering
 */
final class NameCodec
{
    /**
     * Removes SQLite identifier quoting (`"..."`, `` `...` ``, `[...]`, `'...'`) and unescapes doubled quotes.
     */
    public static function unquote(string $raw): string
    {
        $len = strlen($raw);
        if ($len < 2) {
            return $raw;
        }
        $first = $raw[0];
        $last = $raw[$len - 1];
        if ($first === '[' && $last === ']') {
            return substr($raw, 1, -1);
        }
        if (($first === '"' || $first === '`' || $first === "'") && $last === $first) {
            return str_replace($first . $first, $first, substr($raw, 1, -1));
        }

        return $raw;
    }

    /**
     * Normalizes an identifier using SQLite ASCII case-insensitive comparison.
     */
    public static function normalize(string $name): string
    {
        return strtolower($name);
    }

    /**
     * Extracts the name of a table, view, index, common table expression or column.
     *
     * SQLite accepts a zero-length name, but the semantic model names every object and column, so a statement
     * naming one with a zero-length name cannot be represented.
     *
     * @throws AnalysisException When the name is zero-length
     */
    public static function requiredName(Node|Token $element): string
    {
        return self::nonEmptyName(self::extractName($element));
    }

    /**
     * Returns a decoded object or column name, refusing a zero-length one as requiredName() does.
     *
     * @throws AnalysisException When the name is zero-length
     */
    public static function nonEmptyName(string $name): string
    {
        if ($name === '') {
            throw new AnalysisException('The semantic model cannot represent a table, view, index or column with a zero-length name.');
        }

        return $name;
    }

    /**
     * Extracts the unquoted identifier text from a CST node or token.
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
     * Merges the spans of a non-empty sequence of CST elements into one covering span.
     *
     * @param non-empty-list<Node|Token> $elements
     */
    public static function coverSpan(array $elements): Span
    {
        $start = null;
        $end = 0;
        foreach ($elements as $element) {
            $span = $element instanceof Token ? [$element->offset, $element->end()] : $element->span();
            if ($span === null) {
                continue;
            }
            if ($start === null || $span[0] < $start) {
                $start = $span[0];
            }
            if ($span[1] > $end) {
                $end = $span[1];
            }
        }

        return new Span($start ?? 0, $end);
    }

    /**
     * Extracts a qualified name from an `(nm, dbnm)` pair used by SQLite table/view/index rules.
     */
    public static function fromNmAndDbnm(Node $nm, Node $dbnm): QualifiedName
    {
        $second = self::childNode($dbnm, 'nm');
        if ($second !== null) {
            return new QualifiedName(self::requiredName($nm), self::requiredName($second));
        }

        return new QualifiedName(null, self::requiredName($nm));
    }

    /**
     * Extracts a qualified name from a SQLite `fullname` or `trnm` node.
     */
    public static function fromFullname(Node $fullname): QualifiedName
    {
        $nms = self::childNodes($fullname, 'nm');
        if (count($nms) >= 2) {
            return new QualifiedName(self::requiredName($nms[0]), self::requiredName($nms[1]));
        }

        return new QualifiedName(null, $nms !== [] ? self::requiredName($nms[0]) : '');
    }

    /**
     * Extracts `[QualifiedName, ?string $alias]` from a SQLite `xfullname` node.
     *
     * @return array{QualifiedName, ?string}
     */
    public static function fromXfullname(Node $xfullname): array
    {
        $nms = self::childNodes($xfullname, 'nm');
        $hasDot = self::hasToken($xfullname, 'DOT');
        $hasAs = self::hasToken($xfullname, 'AS');
        if ($hasDot && $hasAs && count($nms) >= 3) {
            return [new QualifiedName(self::requiredName($nms[0]), self::requiredName($nms[1])), self::extractName($nms[2])];
        }
        if ($hasDot && count($nms) >= 2) {
            return [new QualifiedName(self::requiredName($nms[0]), self::requiredName($nms[1])), null];
        }
        if ($hasAs && count($nms) >= 2) {
            return [new QualifiedName(null, self::requiredName($nms[0])), self::extractName($nms[1])];
        }

        return [new QualifiedName(null, $nms !== [] ? self::requiredName($nms[0]) : ''), null];
    }

    /**
     * Extracts an optional alias from a SQLite `as` node.
     */
    public static function extractAlias(?Node $asNode): ?string
    {
        if ($asNode === null || $asNode->children === []) {
            return null;
        }
        $nm = self::childNode($asNode, 'nm');
        if ($nm !== null) {
            return self::extractName($nm);
        }
        $tokens = $asNode->tokens();

        return $tokens !== [] ? self::unquote($tokens[0]->text) : null;
    }

    /**
     * Unrolls a list the grammar builds by left recursion, without recursing.
     *
     * The grammar nests a list of n items n levels deep, each level holding the list before it and one more item.
     * Following the nesting by recursion would take a call per item, so the nesting is followed in a loop.
     *
     * @param Closure(Node): ?Node $nested Answers the list nested in a level, or null for the innermost level
     * @return non-empty-list<Node> The levels, innermost first, so their items come in text order
     */
    public static function unroll(Node $list, Closure $nested): array
    {
        $levels = [$list];
        for ($level = $nested($list); $level !== null; $level = $nested($level)) {
            $levels[] = $level;
        }

        return array_reverse($levels);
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
     * Answers the first name that repeats an earlier one, compared as SQLite compares identifiers (ignoring ASCII case), or null.
     *
     * @param list<string> $names
     */
    public static function firstDuplicate(array $names): ?string
    {
        $seen = [];
        foreach ($names as $name) {
            $key = self::normalize($name);
            if (isset($seen[$key])) {
                return $name;
            }
            $seen[$key] = true;
        }

        return null;
    }
}
