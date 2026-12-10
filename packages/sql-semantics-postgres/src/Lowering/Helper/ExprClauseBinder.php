<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\PostgreSql\Lowering\Helper;

use function count;
use function ctype_digit;

use SqlParser\Parser\Node;
use SqlSemantics\Overlay\Binding\RowShape;
use SqlSemantics\Overlay\Diagnostic\DiagnosticCode;
use SqlSemantics\Platform\PostgreSql\Lowering\ExprBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\NameCodec;
use SqlSemantics\Platform\PostgreSql\Lowering\OverlayBuilder;
use SqlSemantics\Platform\PostgreSql\Lowering\Scope;

/**
 * Binds `GROUP BY`, `HAVING`, `ORDER BY`, `WINDOW`, and `LIMIT/OFFSET` clauses for PostgreSQL `SELECT`.
 *
 * @visibility SqlSemantics\Platform\PostgreSql\Lowering
 */
final class ExprClauseBinder
{
    /**
     * Binds `GROUP BY` items, validating positive integer ordinals against the SELECT list.
     */
    public static function bindGroupBy(Node $groupClause, Scope $scope, RowShape $outputShape, OverlayBuilder $builder, string $sql): void
    {
        foreach ($groupClause->find('group_by_item') as $item) {
            $expr = NameCodec::childNode($item, 'a_expr');
            if ($expr === null) {
                continue;
            }
            if (self::checkOrdinal($expr, $outputShape, $builder, 'GROUP BY')) {
                continue;
            }
            ExprBinder::bind($expr, $scope, $builder, $sql, $outputShape);
        }
    }

    /**
     * Binds `ORDER BY` sort items, validating positive integer ordinals and resolving SELECT aliases.
     */
    public static function bindOrderBy(Node $sortClause, Scope $scope, RowShape $outputShape, OverlayBuilder $builder, string $sql): void
    {
        foreach ($sortClause->find('sortby') as $sortby) {
            $expr = NameCodec::childNode($sortby, 'a_expr');
            if ($expr === null) {
                continue;
            }
            if (self::checkOrdinal($expr, $outputShape, $builder, 'ORDER BY')) {
                continue;
            }
            ExprBinder::bind($expr, $scope, $builder, $sql, $outputShape);
        }
    }

    /**
     * Binds a `HAVING`, `WINDOW`, or `LIMIT/OFFSET` clause subtree.
     */
    public static function bindClauseExpressions(Node $clause, Scope $scope, OverlayBuilder $builder, string $sql, ?RowShape $outputShape = null): void
    {
        foreach ($clause->children as $child) {
            if (!$child instanceof Node) {
                continue;
            }
            if ($child->name === 'a_expr' || $child->name === 'c_expr') {
                ExprBinder::bind($child, $scope, $builder, $sql, $outputShape);
                continue;
            }
            self::bindClauseExpressions($child, $scope, $builder, $sql, $outputShape);
        }
    }

    /**
     * Checks whether `$expr` is a bare positive integer ordinal for `GROUP BY`/`ORDER BY` and validates its range.
     */
    public static function checkOrdinal(Node $expr, RowShape $outputShape, OverlayBuilder $builder, string $clauseName): bool
    {
        $tokens = $expr->tokens();
        if (count($tokens) !== 1 || $tokens[0]->name !== 'ICONST' || !ctype_digit($tokens[0]->text)) {
            return false;
        }
        $ord = (int) $tokens[0]->text;
        $max = $outputShape->count();
        if ($ord < 1 || ($outputShape->complete && $ord > $max)) {
            $builder->addError(
                DiagnosticCode::InvalidOrdinal,
                $clauseName . ' position ' . $ord . ' is not in select list',
                NameCodec::spanOf($expr),
            );
        }

        return true;
    }
}
