<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\Sqlite\Lowering\Binder;

use function count;
use function ctype_digit;
use function in_array;
use function spl_object_id;
use function sprintf;

use SqlParser\Lexer\Token;
use SqlParser\Parser\Node;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Platform\Sqlite\Lowering\NameCodec;
use SqlSemantics\Platform\Sqlite\Lowering\StatementAnalysisBuilder;

use function strtoupper;

/**
 * Binds the ORDER BY of a compound SELECT the way SQLite resolves it.
 *
 * The ORDER BY of `a UNION b ORDER BY ...` orders the compound result, so each term must name one of its columns:
 * a column number, the alias of a result column of any branch, or an expression equal to a result expression of
 * some branch once both are resolved against that branch's FROM clause. A term that is none of these is an error,
 * even when it would resolve against the FROM clause of the last branch.
 *
 * Terms that match name result columns, not table columns, so they produce no column references.
 *
 * @visibility SqlSemantics\Platform\Sqlite\Lowering
 */
final class CompoundOrderBinder
{
    /**
     * Checks every term of a compound ORDER BY against the result columns of the compound.
     *
     * @param list<Node> $branches The `oneselect` nodes of the compound, left to right
     */
    public static function bind(Node $sortList, array $branches, Scope $scope, int $columnCount, StatementAnalysisBuilder $builder, string $sql): void
    {
        foreach (self::terms($sortList) as $index => $term) {
            $expr = self::withoutCollation($term);
            $ordinal = self::ordinal($expr);
            if ($ordinal !== null && ($ordinal < 1 || $ordinal > $columnCount)) {
                $builder->addError(
                    DiagnosticCode::InvalidOrdinal,
                    sprintf('%s ORDER BY term out of range - should be between 1 and %d.', self::nth($index + 1), $columnCount),
                    NameCodec::spanOf($term),
                );
            } elseif ($ordinal === null && !self::matches($expr, $branches, $scope, $sql)) {
                $builder->addError(
                    DiagnosticCode::UnknownColumn,
                    sprintf('%s ORDER BY term does not match any column in the result set.', self::nth($index + 1)),
                    NameCodec::spanOf($term),
                );
            }
        }
    }

    /**
     * Reports whether a term names a result column of some branch, by alias or by an equal expression.
     *
     * @param list<Node> $branches
     */
    public static function matches(Node $expr, array $branches, Scope $scope, string $sql): bool
    {
        $name = self::bareName($expr);
        foreach ($branches as $branch) {
            $list = NameCodec::childNode($branch, 'selcollist');
            $items = $list !== null ? SelectBinder::flattenSelectList($list) : [];
            if ($name !== null && in_array($name, self::aliases($items), true)) {
                return true;
            }
            $from = NameCodec::childNode($branch, 'from');
            $branchScope = $from !== null ? FromBinder::bindFrom($from, $scope, new StatementAnalysisBuilder(), $sql) : $scope;
            $target = self::canonical($expr, $branchScope, $sql);
            if ($target === null) {
                continue;
            }
            foreach ($items as $item) {
                $itemExpr = NameCodec::childNode($item, 'expr');
                $isColumn = count($target) === 1 && $target[0] !== '' && $target[0][0] === '@';
                if ($itemExpr === null ? $isColumn : self::canonical($itemExpr, $branchScope, $sql) === $target) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Answers the normalized `AS` aliases of select list items.
     *
     * The grammar spells an alias `as: AS nm | ids`, where the `ids` alternative is the identifier token itself.
     *
     * @param list<Node> $items
     * @return list<string>
     */
    public static function aliases(array $items): array
    {
        $aliases = [];
        foreach ($items as $item) {
            $as = NameCodec::childNode($item, 'as');
            $name = $as !== null ? (NameCodec::childNode($as, 'nm') ?? ($as->children[0] ?? null)) : null;
            if ($name !== null) {
                $aliases[] = NameCodec::normalize(NameCodec::extractName($name));
            }
        }

        return $aliases;
    }

    /**
     * Resolves an expression against a scope and answers its tokens with every column reference replaced by the column it denotes.
     *
     * Answers null when the expression does not resolve against the scope.
     *
     * @return list<string>|null
     */
    public static function canonical(Node $expr, Scope $scope, string $sql): ?array
    {
        $scratch = new StatementAnalysisBuilder();
        ExprBinder::bindExpr($expr, $scope, $scratch, $sql);
        if ($scratch->diagnostics !== []) {
            return null;
        }
        $parts = [];
        $last = null;
        foreach ($expr->tokens() as $token) {
            $reference = null;
            foreach ($scratch->columns as $column) {
                if ($column->span->start <= $token->offset && $token->end() <= $column->span->end) {
                    $reference = $column;
                    break;
                }
            }
            if ($reference === null) {
                $parts[] = $token->name === 'STRING' ? $token->text : strtoupper($token->text);
                $last = null;
            } elseif ($reference !== $last) {
                $parts[] = '@' . ($reference->column !== null ? (string) spl_object_id($reference->column) : NameCodec::normalize($reference->name));
                $last = $reference;
            }
        }

        return $parts;
    }

    /**
     * Answers the term expressions of a `sortlist`, left to right.
     *
     * @return list<Node>
     */
    public static function terms(Node $sortList): array
    {
        $terms = [];
        foreach (NameCodec::unroll($sortList, static fn (Node $level): ?Node => NameCodec::childNode($level, 'sortlist')) as $level) {
            $expr = NameCodec::childNode($level, 'expr');
            if ($expr !== null) {
                $terms[] = $expr;
            }
        }

        return $terms;
    }

    /**
     * Strips a top-level `COLLATE` from a term, which SQLite ignores when matching it to a result column.
     */
    public static function withoutCollation(Node $expr): Node
    {
        $inner = NameCodec::childNode($expr, 'expr');

        return $inner !== null && NameCodec::hasToken($expr, 'COLLATE') && count($expr->children) === 3 ? self::withoutCollation($inner) : $expr;
    }

    /**
     * Answers the column number a term spells as an integer literal, or null for any other term.
     */
    public static function ordinal(Node $expr): ?int
    {
        $tokens = $expr->tokens();

        return count($tokens) === 1 && $tokens[0]->name === 'INTEGER' && ctype_digit($tokens[0]->text) ? (int) $tokens[0]->text : null;
    }

    /**
     * Answers the normalized name a term spells as a single identifier, or null for any other term.
     */
    public static function bareName(Node $expr): ?string
    {
        $tokens = $expr->tokens();
        $token = count($tokens) === 1 ? $tokens[0] : null;

        return $token instanceof Token && in_array($token->name, ['ID', 'STRING'], true) ? NameCodec::normalize(NameCodec::extractName($token)) : null;
    }

    /**
     * Spells a term position the way SQLite's messages do: 1st, 2nd, 3rd, 4th, ... 11th, 12th, 13th, 21st.
     */
    public static function nth(int $position): string
    {
        $suffix = match (true) {
            $position % 100 >= 11 && $position % 100 <= 13 => 'th',
            $position % 10 === 1 => 'st',
            $position % 10 === 2 => 'nd',
            $position % 10 === 3 => 'rd',
            default => 'th',
        };

        return $position . $suffix;
    }
}
