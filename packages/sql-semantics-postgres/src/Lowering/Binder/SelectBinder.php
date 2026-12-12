<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\PostgreSql\Lowering\Binder;

use function count;
use function end;

use SqlParser\Parser\Node;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\QueryScopeKind;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\PostgreSql\Lowering\NameCodec;
use SqlSemantics\Platform\PostgreSql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Span;

/**
 * Binds PostgreSQL `SELECT` statements (including CTEs, set operations, `VALUES`, `TABLE`, stars, and post-clauses).
 *
 * @visibility SqlSemantics\Platform\PostgreSql\Lowering
 */
final class SelectBinder
{
    /**
     * Binds a `SelectStmt`, `select_no_parens`, `select_with_parens`, `select_clause`, or `simple_select` node.
     */
    public static function bindSelect(Node $node, Scope $scope, StatementAnalysisBuilder $builder, string $sql): RowShape
    {
        if ($node->name === 'SelectStmt' || $node->name === 'select_with_parens' || $node->name === 'select_clause') {
            foreach ($node->children as $child) {
                if ($child instanceof Node && ($child->name === 'select_no_parens' || $child->name === 'select_with_parens' || $child->name === 'select_clause' || $child->name === 'simple_select')) {
                    return self::bindSelect($child, $scope, $builder, $sql);
                }
            }

            return new RowShape([], false);
        }
        if ($node->name === 'select_no_parens') {
            return self::bindSelectNoParens($node, $scope, $builder, $sql);
        }
        if ($node->name === 'simple_select') {
            return self::bindSimpleSelect($node, $scope, $builder, $sql);
        }

        return new RowShape([], false);
    }

    /**
     * Binds a `target_list` node against `$scope` and returns its projected `RowShape`.
     */
    public static function bindTargetList(Node $targetList, Scope $scope, StatementAnalysisBuilder $builder, string $sql): RowShape
    {
        $fields = [];
        $complete = true;
        foreach (self::collectTargetElements($targetList) as $el) {
            $tokens = $el->tokens();
            if (count($tokens) === 1 && $tokens[0]->text === '*') {
                [$expanded, $starComplete] = self::expandUnqualifiedStar($scope, NameCodec::spanOf($el));
                foreach ($expanded as $f) {
                    $fields[] = $f;
                }
                if (!$starComplete) {
                    $complete = false;
                }
                continue;
            }
            if (count($tokens) >= 3 && end($tokens)->text === '*') {
                $parts = NameCodec::dottedParts($el);
                $qualStar = $parts !== [] ? $parts[count($parts) - 1] : '';
                [$expanded, $starComplete] = self::expandQualifiedStar($qualStar, $scope, $builder, NameCodec::spanOf($el));
                foreach ($expanded as $f) {
                    $fields[] = $f;
                }
                if (!$starComplete) {
                    $complete = false;
                }
                continue;
            }
            $fields[] = self::bindTargetElement($el, $scope, $builder, $sql);
        }

        return new RowShape($fields, $complete);
    }

    /**
     * Binds a `select_no_parens` node (optional `WITH`, core `select_clause`, `ORDER BY`, `LIMIT/OFFSET`).
     */
    public static function bindSelectNoParens(Node $node, Scope $scope, StatementAnalysisBuilder $builder, string $sql): RowShape
    {
        $withClause = NameCodec::childNode($node, 'with_clause');
        $selectScope = $withClause !== null ? CteBinder::bindWithClause($withClause, $scope, $builder, $sql) : $scope;
        $clause = NameCodec::childNode($node, 'select_clause') ?? NameCodec::childNode($node, 'simple_select');
        $shape = $clause !== null ? self::bindSelect($clause, $selectScope, $builder, $sql) : new RowShape([], false);
        $postScope = $selectScope;
        if ($clause !== null) {
            $simple = $clause->name === 'simple_select' ? $clause : NameCodec::childNode($clause, 'simple_select');
            $fromClause = $simple !== null ? NameCodec::childNode($simple, 'from_clause') : null;
            if ($fromClause !== null) {
                $postScope = FromBinder::bindFromClause($fromClause, $selectScope, new StatementAnalysisBuilder(), '');
            }
        }
        $optSort = NameCodec::childNode($node, 'opt_sort_clause');
        $sortClause = NameCodec::childNode($node, 'sort_clause') ?? ($optSort !== null ? NameCodec::childNode($optSort, 'sort_clause') : null);
        if ($sortClause !== null) {
            ExprClauseBinder::bindOrderBy($sortClause, $postScope, $shape, $builder, $sql);
        }
        $limitClause = NameCodec::childNode($node, 'select_limit') ?? NameCodec::childNode($node, 'opt_select_limit');
        if ($limitClause !== null) {
            ExprClauseBinder::bindClauseExpressions($limitClause, $postScope, $builder, $sql);
        }

        return $shape;
    }

    /**
     * Binds a `simple_select` node (set operation, `VALUES`, `TABLE`, or standard `SELECT` core).
     */
    public static function bindSimpleSelect(Node $simple, Scope $scope, StatementAnalysisBuilder $builder, string $sql): RowShape
    {
        $subClauses = NameCodec::childNodes($simple, 'select_clause');
        if (count($subClauses) >= 2) {
            $leftScope = $scope->withScopeId($builder->openScope(QueryScopeKind::SetOperationBranch, $scope->scopeId, NameCodec::spanOf($subClauses[0])));
            $rightScope = $scope->withScopeId($builder->openScope(QueryScopeKind::SetOperationBranch, $scope->scopeId, NameCodec::spanOf($subClauses[1])));
            $left = self::bindSelect($subClauses[0], $leftScope, $builder, $sql);
            $right = self::bindSelect($subClauses[1], $rightScope, $builder, $sql);
            if ($left->complete && $right->complete && $left->count() !== $right->count()) {
                $builder->addError(DiagnosticCode::ColumnCountMismatch, 'Each UNION/INTERSECT/EXCEPT query must have the same number of columns', NameCodec::spanOf($simple));
            }

            return $left;
        }
        $values = NameCodec::childNode($simple, 'values_clause');
        if ($values !== null) {
            return self::bindValues($values, $scope, $builder, $sql);
        }
        if (NameCodec::hasToken($simple, 'TABLE')) {
            $relExpr = NameCodec::childNode($simple, 'relation_expr');
            if ($relExpr === null) {
                return new RowShape([], false);
            }
            [, $visible] = FromBinder::resolveRelation(NameCodec::qualifiedName($relExpr), null, NameCodec::spanOf($relExpr), $scope, $builder, false);

            return $visible->shape;
        }

        return self::bindSelectCore($simple, $scope, $builder, $sql);
    }

    /**
     * Binds the core clauses (`FROM`, `WHERE`, target list, `GROUP BY`, `HAVING`, `WINDOW`) of a `simple_select`.
     */
    public static function bindSelectCore(Node $simple, Scope $scope, StatementAnalysisBuilder $builder, string $sql): RowShape
    {
        $fromClause = NameCodec::childNode($simple, 'from_clause');
        $coreScope = $fromClause !== null ? FromBinder::bindFromClause($fromClause, $scope, $builder, $sql) : $scope;
        $whereClause = NameCodec::childNode($simple, 'where_clause');
        if ($whereClause !== null) {
            ExprClauseBinder::bindClauseExpressions($whereClause, $coreScope, $builder, $sql);
        }
        $optTarget = NameCodec::childNode($simple, 'opt_target_list');
        $targetList = NameCodec::childNode($simple, 'target_list') ?? ($optTarget !== null ? NameCodec::childNode($optTarget, 'target_list') : null);
        $shape = $targetList !== null ? self::bindTargetList($targetList, $coreScope, $builder, $sql) : new RowShape([], true);
        $groupClause = NameCodec::childNode($simple, 'group_clause');
        if ($groupClause !== null) {
            ExprClauseBinder::bindGroupBy($groupClause, $coreScope, $shape, $builder, $sql);
        }
        $havingClause = NameCodec::childNode($simple, 'having_clause');
        if ($havingClause !== null) {
            ExprClauseBinder::bindClauseExpressions($havingClause, $coreScope, $builder, $sql, $shape);
        }
        $windowClause = NameCodec::childNode($simple, 'window_clause');
        if ($windowClause !== null) {
            ExprClauseBinder::bindClauseExpressions($windowClause, $coreScope, $builder, $sql);
        }

        return $shape;
    }

    /**
     * Binds a `values_clause` node, naming columns `column1`, `column2`, ... per PostgreSQL rules.
     */
    public static function bindValues(Node $values, Scope $scope, StatementAnalysisBuilder $builder, string $sql): RowShape
    {
        $fields = [];
        $first = true;
        foreach ($values->find('expr_list') as $list) {
            $idx = 1;
            foreach (self::collectExprList($list) as $expr) {
                [$type, $nullability] = ExprBinder::bind($expr, $scope, $builder, $sql);
                if ($first) {
                    $fields[] = new Field('column' . $idx, NameCodec::spanOf($expr), $type, $nullability);
                }
                ++$idx;
            }
            $first = false;
        }

        return new RowShape($fields, true);
    }

    /**
     * Binds a single non-star `target_el` node into an output `Field`.
     */
    public static function bindTargetElement(Node $el, Scope $scope, StatementAnalysisBuilder $builder, string $sql): Field
    {
        $expr = NameCodec::childNode($el, 'a_expr');
        $colCountBefore = count($builder->columns);
        [$type, $nullability] = $expr !== null ? ExprBinder::bind($expr, $scope, $builder, $sql) : [\SqlSemantics\TypeHint::unknown(), Nullability::Unknown];
        $aliasNode = NameCodec::childNode($el, 'ColLabel') ?? NameCodec::childNode($el, 'BareColLabel');
        $name = $aliasNode !== null
            ? NameCodec::extractName($aliasNode)
            : ($expr !== null ? ExprBinder::inferOutputName($expr) : '?column?');
        $sourceTable = null;
        $sourceColumn = null;
        if ($expr !== null && count($builder->columns) === $colCountBefore + 1) {
            $exprSpan = NameCodec::spanOf($expr);
            $lastCol = $builder->columns[$colCountBefore];
            if ($lastCol->span->start === $exprSpan->start && $lastCol->span->end === $exprSpan->end) {
                $sourceTable = $lastCol->table;
                $sourceColumn = $lastCol->column;
            }
        }

        return new Field($name, NameCodec::spanOf($el), $type, $nullability, $sourceTable, $sourceColumn);
    }

    /**
     * Expands an unqualified `*` across all visible FROM relations in `$scope`.
     *
     * @return array{list<Field>, bool}
     */
    public static function expandUnqualifiedStar(Scope $scope, Span $span): array
    {
        if ($scope->relations === []) {
            return [[], false];
        }
        $fields = [];
        $complete = true;
        foreach ($scope->relations as $rel) {
            if (!$rel->shape->complete) {
                $complete = false;
            }
            foreach ($rel->shape->fields as $f) {
                if ($f->name !== null && $rel->isHiddenColumn($f->name)) {
                    continue;
                }
                $adj = $rel->nullable ? Scope::widenNullability($f) : $f;
                $fields[] = new Field($adj->name, $span, $adj->type, $adj->nullability, $adj->sourceTable, $adj->sourceColumn, true, $rel->alias !== '' ? $rel->alias : $adj->qualifier);
            }
        }

        return [$fields, $complete];
    }

    /**
     * Expands a qualified `qualifier.*` star against a single visible relation in `$scope`.
     *
     * @return array{list<Field>, bool}
     */
    public static function expandQualifiedStar(string $qualifier, Scope $scope, StatementAnalysisBuilder $builder, Span $span): array
    {
        $found = $scope->findQualifier($qualifier);
        if ($found === null) {
            $builder->addError(DiagnosticCode::UnknownTable, 'Missing FROM-clause entry for table "' . $qualifier . '"', $span);

            return [[], false];
        }
        $rel = $found[0];
        $fields = [];
        foreach ($rel->shape->fields as $f) {
            $adj = $rel->nullable ? Scope::widenNullability($f) : $f;
            $fields[] = new Field($adj->name, $span, $adj->type, $adj->nullability, $adj->sourceTable, $adj->sourceColumn, true, $qualifier);
        }

        return [$fields, $rel->shape->complete];
    }

    /**
     * Flattens a left-recursive `target_list` into an ordered list of `target_el` nodes.
     *
     * @return list<Node>
     */
    public static function collectTargetElements(Node $targetList): array
    {
        $result = [];
        foreach ($targetList->children as $child) {
            if (!$child instanceof Node) {
                continue;
            }
            if ($child->name === 'target_list') {
                foreach (self::collectTargetElements($child) as $nested) {
                    $result[] = $nested;
                }
            } elseif ($child->name === 'target_el') {
                $result[] = $child;
            }
        }

        return $result;
    }

    /**
     * Flattens a left-recursive `expr_list` into an ordered list of `a_expr` nodes.
     *
     * @return list<Node>
     */
    public static function collectExprList(Node $exprList): array
    {
        $result = [];
        foreach ($exprList->children as $child) {
            if (!$child instanceof Node) {
                continue;
            }
            if ($child->name === 'expr_list') {
                foreach (self::collectExprList($child) as $nested) {
                    $result[] = $nested;
                }
            } elseif ($child->name === 'a_expr') {
                $result[] = $child;
            }
        }

        return $result;
    }
}
