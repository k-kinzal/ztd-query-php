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

    private readonly LegacySelectBinder $legacyBinder;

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
        $this->legacyBinder = new LegacySelectBinder($builder, $this, $this->fromBinder, $this->itemBinder, $this->clauseBinder);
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
     * Exposes the shared binder for MySQL 5.6 and 5.7 select trees.
     */
    public function legacyBinder(): LegacySelectBinder
    {
        return $this->legacyBinder;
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
            'select', 'select_init', 'select_paren', 'select_init2', 'select_part2_derived', 'view_select', 'view_select_aux', 'create_view_select', 'create_view_select_paren' => $this->legacyBinder->bindSelect($node, $scope),
            'select_part2', 'create_select' => $this->legacyBinder->bindSpecification($node, $scope),
            'select_derived_union' => $this->legacyBinder->bindDerivedUnion($node, $scope),
            default => $this->unwrapQuery($node, $scope),
        };
    }

    /**
     * Unwraps wrapper nodes like `select_stmt`, `select_stmt_with_into` (`SELECT ... INTO` after the query, MySQL 8.0 and later), `subquery`, `table_subquery`, `query_expression_parens`, `view_query_block`.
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
                'create_select',
                'select_paren',
                'select_init2',
                'select_into',
                'select_from',
                'select_stmt_with_into',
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
     *
     * ORDER BY and LIMIT of a lone SELECT see its FROM items, although the grammar attaches them to `query_expression`.
     */
    public function bindQueryExpression(Node $node, Scope $scope): ?RowShape
    {
        $activeScope = $scope;
        $withNode = NameCodec::firstChild($node, ['with_clause', 'opt_with_clause']);
        if ($withNode !== null) {
            $activeScope = $this->cteBinder->bindWithClause($withNode, $activeScope);
        }
        $body = NameCodec::firstChild($node, ['query_expression_body', 'query_expression_parens']);
        $specification = $body !== null ? self::singleSpecification($body) : null;
        if ($specification !== null) {
            return $this->bindQuerySpec($specification, $activeScope, $node);
        }
        $shape = $body !== null ? $this->bindQuery($body, $activeScope) : null;
        $aliases = $shape !== null ? $this->aliasMapFromShape($shape) : [];
        $this->clauseBinder->bindClauses($node, $activeScope, $aliases);

        return $shape;
    }

    /**
     * Answers the `query_specification` a `query_expression_body` consists of, or null for a set operation or a parenthesized query.
     */
    public static function singleSpecification(Node $body): ?Node
    {
        if ($body->name !== 'query_expression_body' || count(NameCodec::directChildren($body, ['query_expression_body', 'query_primary', 'query_expression_parens'])) !== 1) {
            return null;
        }
        $primary = NameCodec::firstChild($body, ['query_primary']);

        return $primary !== null ? NameCodec::firstChild($primary, ['query_specification']) : null;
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
     *
     * @param Node|null $trailing The enclosing `query_expression` whose ORDER BY and LIMIT belong to this lone SELECT
     */
    public function bindQuerySpec(Node $node, Scope $scope, ?Node $trailing = null): RowShape
    {
        $itemList = NameCodec::firstChild($node, ['select_item_list']);
        if ($itemList === null) {
            return $this->legacyBinder->bindSpecification($node, $scope);
        }
        $fromNode = NameCodec::firstChild($node, ['opt_from_clause', 'from_clause']);
        $queryScope = $fromNode !== null ? $this->fromBinder->bindFromClause($fromNode, $scope) : $scope;
        $shape = $this->itemBinder->bindSelectItemList($itemList, $queryScope);
        $aliases = $this->aliasMapFromShape($shape);
        $this->clauseBinder->bindClauses($node, $queryScope, $aliases);
        if ($trailing !== null) {
            $this->clauseBinder->bindClauses($trailing, $queryScope, $aliases);
        }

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
