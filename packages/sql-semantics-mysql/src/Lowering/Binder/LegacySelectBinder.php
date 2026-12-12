<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Lowering\Binder;

use function in_array;
use function sprintf;

use SqlParser\Lexer\Token;
use SqlParser\Parser\Node;
use SqlSemantics\Binding\QueryScopeKind;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Platform\MySql\Lowering\NameCodec;
use SqlSemantics\Platform\MySql\Lowering\StatementAnalysisBuilder;

use function strtoupper;

/**
 * Binds the select trees of the MySQL 5.6 and 5.7 grammars, which spell queries, unions and derived tables differently from MySQL 8.0.
 *
 * MySQL 5.6 and 5.7 parse a derived table `(SELECT ...) alias` as `table_factor: ( select_derived_union ) opt_table_alias`,
 * where the leftmost query is itself a `table_factor` that starts with `SELECT`. The same production also accepts a
 * parenthesized join list `(t1, t2 JOIN t3)`, so the tree decides which of the two a parenthesized factor is.
 *
 * @visibility SqlSemantics\Platform\MySql\Lowering
 */
final class LegacySelectBinder
{
    /**
     * Nodes that only group the parts of a legacy query specification and never change its meaning.
     */
    private const GROUPING = ['select_options_and_item_list', 'select_part2_derived', 'select_init2_derived', 'select_derived2'];

    /**
     * Creates a binder for MySQL 5.6 and 5.7 select trees.
     *
     * @param StatementAnalysisBuilder $builder Shared analysis accumulator for this statement.
     * @param SelectBinder $selectBinder Binder for nested queries and set-operation shapes.
     * @param FromBinder $fromBinder Binder for FROM clauses.
     * @param SelectItemBinder $itemBinder Binder for select lists.
     * @param ExprClauseBinder $clauseBinder Binder for WHERE, GROUP BY, HAVING, ORDER BY and LIMIT.
     */
    public function __construct(
        private readonly StatementAnalysisBuilder $builder,
        private readonly SelectBinder $selectBinder,
        private readonly FromBinder $fromBinder,
        private readonly SelectItemBinder $itemBinder,
        private readonly ExprClauseBinder $clauseBinder,
    ) {
    }

    /**
     * Binds a `select` / `select_init` / `select_paren` / `view_select` tree with its optional `union_clause`.
     */
    public function bindSelect(Node $node, Scope $scope): ?RowShape
    {
        $leftNode = null;
        $unionNode = null;
        foreach ($node->children as $child) {
            if (!$child instanceof Node) {
                continue;
            }
            if (in_array($child->name, ['union_clause', 'opt_union_clause', 'union_opt'], true)) {
                $unionNode = $child->isEmpty() ? null : $child;
            } elseif (in_array($child->name, ['select_init', 'select_init2', 'select_paren', 'select_part2', 'select_part2_derived', 'select_into', 'view_select_aux', 'create_view_select', 'create_view_select_paren'], true)) {
                $leftNode = $child;
            }
        }
        if ($leftNode === null) {
            return null;
        }
        if ($unionNode === null) {
            return $this->selectBinder->bindQuery($leftNode, $scope);
        }
        $leftScopeId = $this->builder->openScope(QueryScopeKind::SetOperationBranch, NameCodec::spanOf($leftNode), $scope->scopeId);
        $leftShape = $this->selectBinder->bindQuery($leftNode, $scope->withScopeId($leftScopeId));
        $rightShape = $this->bindUnion($unionNode, $scope);

        return $this->selectBinder->combineSetBranches($leftShape, $rightShape, $unionNode);
    }

    /**
     * Binds a `union_clause` / `opt_union_clause` / `union_opt` chain, opening a set-operation branch scope per query.
     */
    public function bindUnion(Node $node, Scope $scope): ?RowShape
    {
        $shape = null;
        foreach ($node->children as $child) {
            if (!$child instanceof Node) {
                continue;
            }
            if (in_array($child->name, ['union_list', 'union_clause', 'opt_union_clause', 'union_opt'], true)) {
                $branch = $this->bindUnion($child, $scope);
                $shape = $shape === null ? $branch : $this->selectBinder->combineSetBranches($shape, $branch, $child);
            } elseif (in_array($child->name, ['select_init', 'select_init2', 'select_paren', 'select_part2', 'select_part2_derived', 'select_into'], true)) {
                $branchScopeId = $this->builder->openScope(QueryScopeKind::SetOperationBranch, NameCodec::spanOf($child), $scope->scopeId);
                $branch = $this->selectBinder->bindQuery($child, $scope->withScopeId($branchScopeId));
                $shape = $shape === null ? $branch : $this->selectBinder->combineSetBranches($shape, $branch, $child);
            }
        }

        return $shape;
    }

    /**
     * Binds one legacy query specification: `select_part2`, `create_select`, a 5.x `query_specification`, or a `SELECT` table factor.
     *
     * The select list and the FROM clause sit at different depths across releases: MySQL 5.6 nests FROM under
     * `select_into: select_from` and 5.7 derived queries carry it in a sibling `table_expression`.
     */
    public function bindSpecification(Node $node, Scope $scope): RowShape
    {
        $container = self::part($node, ['select_into', 'select_from', 'opt_select_from', 'from_clause', 'opt_from_clause', 'table_expression']);
        if ($container !== null && $container->name === 'opt_select_from') {
            $container = NameCodec::firstChild($container, ['select_from']);
        }
        $holders = [];
        $from = null;
        if ($container !== null) {
            $selectFrom = $container->name === 'select_into' ? NameCodec::firstChild($container, ['select_from']) : null;
            $holders = $selectFrom !== null ? [$container, $selectFrom] : [$container];
            $from = in_array($container->name, ['select_into', 'select_from', 'table_expression'], true)
                ? NameCodec::firstChild($selectFrom ?? $container, ['from_clause', 'opt_from_clause', 'join_table_list'])
                : $container;
        }
        $queryScope = $from !== null ? $this->fromBinder->bindFromClause($from, $scope) : $scope;
        $itemList = self::part($node, ['select_item_list']);
        $shape = $itemList !== null ? $this->itemBinder->bindSelectItemList($itemList, $queryScope) : new RowShape([], false);
        $aliases = $this->selectBinder->aliasMapFromShape($shape);
        $this->clauseBinder->bindClauses($node, $queryScope, $aliases);
        foreach ($holders as $holder) {
            $this->clauseBinder->bindClauses($holder, $queryScope, $aliases);
        }

        return $shape;
    }

    /**
     * Binds a parenthesized `table_factor: ( select_derived_union ) opt_table_alias` as a derived table or as a join list.
     *
     * A derived table opens its own scope and sees no sibling FROM items, since MySQL 5.6 and 5.7 have no `LATERAL`.
     */
    public function bindParenthesizedFactor(Node $factor, Scope $scope, bool $writeTargets): Scope
    {
        $union = NameCodec::firstChild($factor, ['select_derived_union']);
        if ($union === null) {
            return $scope;
        }
        if (!self::isDerivedQuery($union)) {
            $list = self::joinList($union);

            return $list !== null ? $this->fromBinder->bindFromClause($list, $scope, $writeTargets) : $scope;
        }
        $aliasNode = NameCodec::firstChild($factor, ['opt_table_alias']);
        $alias = $aliasNode !== null ? (NameCodec::alias($aliasNode) ?? '') : '';
        $derivedScopeId = $this->builder->openScope(QueryScopeKind::DerivedTable, NameCodec::spanOf($union), $scope->scopeId, $alias !== '' ? $alias : null);
        $shape = $this->bindDerivedUnion($union, $scope->withoutSiblings($derivedScopeId)) ?? new RowShape([], false);
        $this->selectBinder->cteBinder()->checkDuplicateColumns($shape, NameCodec::spanOf($factor));
        if ($alias !== '' && $scope->hasLocalAlias($alias)) {
            $this->builder->addError(DiagnosticCode::DuplicateAlias, sprintf("Not unique table/alias: '%s'.", $alias), NameCodec::spanOf($factor));
        }

        return $scope->withRelation(new VisibleRelation($alias, $shape));
    }

    /**
     * Binds the query inside a derived table: one `SELECT` table factor, or a left-deep `UNION` of query specifications.
     */
    public function bindDerivedUnion(Node $union, Scope $scope): ?RowShape
    {
        $left = NameCodec::firstChild($union, ['select_derived_union']);
        $right = NameCodec::firstChild($union, ['query_specification']);
        if ($left !== null && $right !== null) {
            $leftScopeId = $this->builder->openScope(QueryScopeKind::SetOperationBranch, NameCodec::spanOf($left), $scope->scopeId);
            $rightScopeId = $this->builder->openScope(QueryScopeKind::SetOperationBranch, NameCodec::spanOf($right), $scope->scopeId);
            $leftShape = $this->bindDerivedUnion($left, $scope->withScopeId($leftScopeId));
            $rightShape = $this->selectBinder->bindQuery($right, $scope->withScopeId($rightScopeId));

            return $this->selectBinder->combineSetBranches($leftShape, $rightShape, $union);
        }
        $factor = self::selectFactor($union);
        if ($factor === null) {
            return null;
        }
        $shape = $this->bindSpecification($factor, $scope);
        $order = DdlBinder::findDescendant($union, ['order_or_limit']);
        if ($order !== null) {
            $this->clauseBinder->bindClauses($order, $scope, $this->selectBinder->aliasMapFromShape($shape));
        }

        return $shape;
    }

    /**
     * Reports whether a parenthesized `select_derived_union` holds a query rather than a join list.
     */
    public static function isDerivedQuery(Node $union): bool
    {
        return NameCodec::firstChild($union, ['query_specification']) !== null || self::selectFactor($union) !== null;
    }

    /**
     * Answers the `SELECT` table factor a `select_derived_union` starts with, or null when it holds something else.
     */
    public static function selectFactor(Node $union): ?Node
    {
        $list = self::joinList($union);
        if ($list === null || NameCodec::firstChild($list, ['derived_table_list']) !== null) {
            return null;
        }
        $escaped = NameCodec::firstChild($list, ['esc_table_ref']);
        $ref = $escaped !== null ? NameCodec::firstChild($escaped, ['table_ref']) : null;
        $factor = $ref !== null ? NameCodec::firstChild($ref, ['table_factor']) : null;
        if ($factor === null) {
            return null;
        }
        $first = $factor->children[0] ?? null;
        $startsWithSelect = $first instanceof Token && strtoupper($first->text) === 'SELECT';

        return $startsWithSelect || NameCodec::firstChild($factor, ['select_derived_init']) !== null ? $factor : null;
    }

    /**
     * Answers the `derived_table_list` under the leftmost `select_derived` of a `select_derived_union`.
     */
    public static function joinList(Node $union): ?Node
    {
        $select = NameCodec::firstChild($union, ['select_derived']);

        return $select !== null ? NameCodec::firstChild($select, ['derived_table_list']) : null;
    }

    /**
     * Finds a direct child with one of the given names, looking through nodes that only group a query specification.
     *
     * @param list<string> $names
     */
    public static function part(Node $node, array $names): ?Node
    {
        $found = NameCodec::firstChild($node, $names);
        if ($found !== null) {
            return $found;
        }
        foreach ($node->children as $child) {
            if ($child instanceof Node && in_array($child->name, self::GROUPING, true)) {
                $found = self::part($child, $names);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }
}
