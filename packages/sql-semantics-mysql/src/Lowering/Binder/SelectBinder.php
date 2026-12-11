<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Lowering\Binder;

use function count;
use function in_array;

use SqlParser\Parser\Node;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\QueryScopeKind;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\MySql\Lowering\NameCodec;
use SqlSemantics\Platform\MySql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\MySql\Lowering\TypeMapper;

use function strtolower;

/**
 * Binds MySQL SELECT, UNION/INTERSECT/EXCEPT, TABLE, VALUES ROW(...), and legacy 5.6/5.7 select trees.
 *
 * @visibility SqlSemantics\Platform\MySql\Lowering
 */
final class SelectBinder
{
    private readonly ExprBinder $exprBinder;

    private readonly ExprClauseBinder $clauseBinder;

    private readonly CteBinder $cteBinder;

    private readonly FromBinder $fromBinder;

    private readonly SelectItemBinder $itemBinder;

    /**
     * Creates a MySQL query binder and its collaborator binders.
     *
     * @param StatementAnalysisBuilder $builder Shared analysis accumulator for this statement.
     */
    public function __construct(private readonly StatementAnalysisBuilder $builder)
    {
        $this->exprBinder = new ExprBinder($builder, $this);
        $this->clauseBinder = new ExprClauseBinder($this->exprBinder);
        $this->cteBinder = new CteBinder($builder, $this);
        $this->fromBinder = new FromBinder($builder, $this, $this->exprBinder, $this->cteBinder);
        $this->itemBinder = new SelectItemBinder($builder, $this->exprBinder);
    }

    /**
     * Exposes the shared expression binder for DML/DDL binders.
     */
    public function exprBinder(): ExprBinder
    {
        return $this->exprBinder;
    }

    /**
     * Exposes the shared FROM/JOIN binder for DML binders.
     */
    public function fromBinder(): FromBinder
    {
        return $this->fromBinder;
    }

    /**
     * Exposes the shared CTE binder for DML binders.
     */
    public function cteBinder(): CteBinder
    {
        return $this->cteBinder;
    }

    /**
     * Exposes the shared clause binder for DML binders.
     */
    public function clauseBinder(): ExprClauseBinder
    {
        return $this->clauseBinder;
    }

    /**
     * Binds any MySQL query CST node (`select_stmt`, `query_expression`, `select`, `select_init`, `subquery`, etc.).
     */
    public function bindQuery(Node $node, Scope $scope): ?RowShape
    {
        return match ($node->name) {
            'query_expression' => $this->bindQueryExpression($node, $scope),
            'query_expression_body' => $this->bindQueryBody($node, $scope),
            'query_primary' => $this->bindQueryPrimary($node, $scope),
            'query_specification' => $this->bindQuerySpec($node, $scope),
            'explicit_table' => $this->bindExplicitTable($node, $scope),
            'table_value_constructor' => $this->bindValuesConstructor($node, $scope),
            'select', 'select_init', 'select_paren', 'select_init2', 'select_part2_derived' => $this->bindLegacySelect($node, $scope),
            'select_part2' => $this->bindLegacySelectPart2($node, $scope),
            default => $this->unwrapQuery($node, $scope),
        };
    }

    /**
     * Unwraps wrapper nodes like `select_stmt`, `subquery`, `table_subquery`, `query_expression_parens`, `view_query_block`.
     */
    public function unwrapQuery(Node $node, Scope $scope): ?RowShape
    {
        foreach ($node->children as $child) {
            if ($child instanceof Node && in_array($child->name, [
                'query_expression',
                'query_expression_body',
                'query_expression_parens',
                'query_expression_with_opt_locking_clauses',
                'query_primary',
                'query_specification',
                'subquery',
                'table_subquery',
                'select',
                'select_init',
                'select_part2',
                'select_paren',
                'select_init2',
                'select_into',
                'select_from',
                'view_query_block',
                'explicit_table',
                'table_value_constructor',
            ], true)) {
                return $this->bindQuery($child, $scope);
            }
        }

        return null;
    }

    /**
     * Binds a MySQL 8.0+ `query_expression` (`[WITH ...] query_expression_body [ORDER BY ...] [LIMIT ...]`).
     */
    public function bindQueryExpression(Node $node, Scope $scope): ?RowShape
    {
        $activeScope = $scope;
        $withNode = NameCodec::firstChild($node, ['with_clause', 'opt_with_clause']);
        if ($withNode !== null) {
            $activeScope = $this->cteBinder->bindWithClause($withNode, $activeScope);
        }
        $body = NameCodec::firstChild($node, ['query_expression_body', 'query_expression_parens']);
        $shape = $body !== null ? $this->bindQuery($body, $activeScope) : null;
        $aliases = $shape !== null ? $this->aliasMapFromShape($shape) : [];
        $this->clauseBinder->bindClauses($node, $activeScope, $aliases);

        return $shape;
    }

    /**
     * Binds a `query_expression_body` (single branch or UNION/INTERSECT/EXCEPT set operation).
     */
    public function bindQueryBody(Node $node, Scope $scope): ?RowShape
    {
        $branches = NameCodec::directChildren($node, ['query_expression_body', 'query_primary', 'query_expression_parens']);
        if (count($branches) === 1) {
            return $this->bindQuery($branches[0], $scope);
        }
        if (count($branches) >= 2) {
            $leftScopeId = $this->builder->openScope(QueryScopeKind::SetOperationBranch, NameCodec::spanOf($branches[0]), $scope->scopeId);
            $rightScopeId = $this->builder->openScope(QueryScopeKind::SetOperationBranch, NameCodec::spanOf($branches[1]), $scope->scopeId);
            $left = $this->bindQuery($branches[0], $scope->withScopeId($leftScopeId));
            $right = $this->bindQuery($branches[1], $scope->withScopeId($rightScopeId));

            return $this->combineSetBranches($left, $right, $node);
        }

        return $this->unwrapQuery($node, $scope);
    }

    /**
     * Binds a `query_primary` (`query_specification`, `table_value_constructor`, or `explicit_table`).
     */
    public function bindQueryPrimary(Node $node, Scope $scope): ?RowShape
    {
        $inner = NameCodec::firstChild($node, ['query_specification', 'table_value_constructor', 'explicit_table', 'query_expression_parens']);

        return $inner !== null ? $this->bindQuery($inner, $scope) : null;
    }

    /**
     * Binds a MySQL 8.0+ `query_specification` (`SELECT ... [FROM ...] [WHERE ...] [GROUP BY ...] [HAVING ...] [WINDOW ...] [QUALIFY ...]`).
     */
    public function bindQuerySpec(Node $node, Scope $scope): RowShape
    {
        $fromNode = NameCodec::firstChild($node, ['opt_from_clause', 'from_clause']);
        $queryScope = $fromNode !== null ? $this->fromBinder->bindFromClause($fromNode, $scope) : $scope;
        $itemList = NameCodec::firstChild($node, ['select_item_list']);
        $shape = $itemList !== null ? $this->itemBinder->bindSelectItemList($itemList, $queryScope) : new RowShape([], false);
        $aliases = $this->aliasMapFromShape($shape);
        $this->clauseBinder->bindClauses($node, $queryScope, $aliases);

        return $shape;
    }

    /**
     * Binds a MySQL 8.0+ `TABLE t` (`explicit_table`) query.
     */
    public function bindExplicitTable(Node $node, Scope $scope): RowShape
    {
        $tableIdent = NameCodec::firstChild($node, ['table_ident']);
        if ($tableIdent === null) {
            return new RowShape([], false);
        }
        $afterScope = $this->fromBinder->bindBareTableIdent($tableIdent, $scope, null, false);
        $last = $afterScope->relations[count($afterScope->relations) - 1] ?? null;

        return $last !== null ? $last->shape : new RowShape([], false);
    }

    /**
     * Binds a MySQL 8.0+ `VALUES ROW(...), ROW(...)` (`table_value_constructor`) query.
     */
    public function bindValuesConstructor(Node $node, Scope $scope): RowShape
    {
        $list = NameCodec::firstChild($node, ['values_row_list']);
        if ($list === null) {
            return new RowShape([], false);
        }
        $rows = NameCodec::flattenList($list, ['row_value_explicit', 'row_value']);
        $shape = null;
        foreach ($rows as $row) {
            $rowShape = $this->bindValuesRow($row, $scope);
            $shape = $shape === null ? $rowShape : $this->combineSetBranches($shape, $rowShape, $row);
        }

        return $shape ?? new RowShape([], false);
    }

    /**
     * Binds one `ROW(expr, ...)` inside a `VALUES` constructor, yielding `column_0`, `column_1`, ... fields.
     */
    public function bindValuesRow(Node $rowNode, Scope $scope): RowShape
    {
        $valuesNode = NameCodec::firstChild($rowNode, ['opt_values', 'values']);
        if ($valuesNode !== null && $valuesNode->name === 'opt_values') {
            $valuesNode = NameCodec::firstChild($valuesNode, ['values']);
        }
        if ($valuesNode === null) {
            return new RowShape([], true);
        }
        $exprs = NameCodec::flattenList($valuesNode, ['expr_or_default', 'expr']);
        $fields = [];
        foreach ($exprs as $idx => $expr) {
            $info = $this->exprBinder->bind($expr, $scope);
            $fields[] = new Field('column_' . $idx, NameCodec::spanOf($expr), $info['type'], $info['nullability']);
        }

        return new RowShape($fields, true);
    }

    /**
     * Binds legacy MySQL 5.6/5.7 `select` / `select_init` / `select_paren` / `union_clause` trees.
     */
    public function bindLegacySelect(Node $node, Scope $scope): ?RowShape
    {
        $leftShape = null;
        $unionNode = null;
        foreach ($node->children as $child) {
            if (!$child instanceof Node) {
                continue;
            }
            if ($child->name === 'union_clause' || $child->name === 'union_opt') {
                $unionNode = $child;
            } elseif (in_array($child->name, ['select_init', 'select_init2', 'select_paren', 'select_part2', 'select_part2_derived', 'select_into'], true)) {
                $leftShape = $this->bindQuery($child, $scope);
            }
        }
        if ($unionNode !== null) {
            $rightShape = $this->bindLegacyUnion($unionNode, $scope);
            if ($rightShape !== null) {
                return $this->combineSetBranches($leftShape, $rightShape, $unionNode);
            }
        }

        return $leftShape;
    }

    /**
     * Binds a legacy MySQL 5.6/5.7 `union_clause` / `union_opt` chain.
     */
    public function bindLegacyUnion(Node $node, Scope $scope): ?RowShape
    {
        $shape = null;
        foreach ($node->children as $child) {
            if (!$child instanceof Node) {
                continue;
            }
            if ($child->name === 'union_list' || $child->name === 'union_clause' || $child->name === 'union_opt') {
                $branch = $this->bindLegacyUnion($child, $scope);
                $shape = $shape === null ? $branch : $this->combineSetBranches($shape, $branch, $child);
            } elseif (in_array($child->name, ['select_init', 'select_init2', 'select_paren', 'select_part2', 'select_part2_derived', 'select_into'], true)) {
                $branch = $this->bindQuery($child, $scope);
                $shape = $shape === null ? $branch : $this->combineSetBranches($shape, $branch, $child);
            }
        }

        return $shape;
    }

    /**
     * Binds a legacy MySQL 5.6/5.7 `select_part2` node.
     */
    public function bindLegacySelectPart2(Node $node, Scope $scope): RowShape
    {
        $fromNode = NameCodec::firstChild($node, ['select_into', 'select_from', 'from_clause', 'opt_from_clause']);
        if ($fromNode !== null && in_array($fromNode->name, ['select_into', 'select_from'], true)) {
            $innerFrom = NameCodec::firstChild($fromNode, ['from_clause', 'opt_from_clause']);
            $queryScope = $innerFrom !== null ? $this->fromBinder->bindFromClause($innerFrom, $scope) : $scope;
        } else {
            $queryScope = $fromNode !== null ? $this->fromBinder->bindFromClause($fromNode, $scope) : $scope;
        }
        $optionsAndItems = NameCodec::firstChild($node, ['select_options_and_item_list', 'select_item_list']);
        $itemList = $optionsAndItems !== null && $optionsAndItems->name === 'select_options_and_item_list'
            ? NameCodec::firstChild($optionsAndItems, ['select_item_list'])
            : $optionsAndItems;
        $shape = $itemList !== null ? $this->itemBinder->bindSelectItemList($itemList, $queryScope) : new RowShape([], false);
        $aliases = $this->aliasMapFromShape($shape);
        $this->clauseBinder->bindClauses($node, $queryScope, $aliases);
        if ($fromNode !== null && in_array($fromNode->name, ['select_into', 'select_from'], true)) {
            $this->clauseBinder->bindClauses($fromNode, $queryScope, $aliases);
        }

        return $shape;
    }

    /**
     * Combines two set-operation branches (`UNION`, `INTERSECT`, `EXCEPT`), checking column counts and widening types.
     */
    public function combineSetBranches(?RowShape $left, ?RowShape $right, Node $opNode): ?RowShape
    {
        if ($left === null) {
            return $right;
        }
        if ($right === null) {
            return $left;
        }
        if ($left->complete && $right->complete && count($left->fields) !== count($right->fields)) {
            $this->builder->addError(
                DiagnosticCode::ColumnCountMismatch,
                sprintf('Set operation branches have different column counts (%d vs %d).', count($left->fields), count($right->fields)),
                NameCodec::spanOf($opNode),
            );
        }
        $merged = [];
        foreach ($left->fields as $idx => $leftField) {
            $rightField = $right->fields[$idx] ?? null;
            $type = $rightField !== null ? TypeMapper::widen($leftField->type, $rightField->type) : $leftField->type;
            $nullability = $rightField !== null && ($leftField->nullability === Nullability::Nullable || $rightField->nullability === Nullability::Nullable)
                ? Nullability::Nullable
                : $leftField->nullability;
            $merged[] = new Field($leftField->name, $leftField->span, $type, $nullability);
        }

        return new RowShape($merged, $left->complete && $right->complete);
    }

    /**
     * Builds a lowercase alias lookup map from a `RowShape` for GROUP BY / HAVING / ORDER BY resolution.
     *
     * @return array<string, Field>
     */
    public function aliasMapFromShape(RowShape $shape): array
    {
        $map = [];
        foreach ($shape->fields as $field) {
            if ($field->name === null) {
                continue;
            }
            $key = strtolower($field->name);
            if (!isset($map[$key])) {
                $map[$key] = $field;
            }
        }

        return $map;
    }
}
