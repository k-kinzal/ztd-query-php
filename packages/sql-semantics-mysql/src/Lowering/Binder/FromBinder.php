<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Lowering\Binder;

use SqlParser\Lexer\Token;
use SqlParser\Parser\Node;
use SqlSemantics\Binding\ColumnReference;
use SqlSemantics\Binding\ColumnResolutionKind;
use SqlSemantics\Binding\QueryScopeKind;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\MySql\Lowering\NameCodec;
use SqlSemantics\Platform\MySql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\TypeHint;

/**
 * Binds MySQL FROM clauses, joins, single tables, derived subqueries, and JSON_TABLE across 5.6–9.1 grammars.
 *
 * @visibility SqlSemantics\Platform\MySql\Lowering
 */
final class FromBinder
{
    /**
     * Creates a FROM/JOIN binder backed by the shared analysis, query, expression, and CTE binders.
     *
     * @param StatementAnalysisBuilder $builder      Accumulator for table references and diagnostics.
     * @param SelectBinder   $selectBinder Query binder for derived tables.
     * @param ExprBinder     $exprBinder   Expression binder for ON clauses and JSON_TABLE arguments.
     * @param CteBinder      $cteBinder    CTE helper for derived column alias lists.
     */
    public function __construct(
        private readonly StatementAnalysisBuilder $builder,
        private readonly SelectBinder $selectBinder,
        private readonly ExprBinder $exprBinder,
        private readonly CteBinder $cteBinder,
    ) {
    }

    /**
     * Binds an `opt_from_clause`, `from_clause`, `from_tables`, or `table_reference_list` node into a scope.
     */
    public function bindFromClause(Node $node, Scope $scope, bool $writeTargets = false): Scope
    {
        if (in_array($node->name, ['opt_from_clause', 'from_clause', 'from_tables'], true)) {
            $list = NameCodec::firstChild($node, ['from_clause', 'from_tables', 'table_reference_list']);

            return $list !== null ? $this->bindFromClause($list, $scope, $writeTargets) : $scope;
        }
        if ($node->name === 'table_reference_list') {
            $current = $scope;
            foreach (NameCodec::flattenList($node, ['table_reference', 'join_table_list']) as $item) {
                $current = $this->bindTableItem($item, $current, $writeTargets);
            }

            return $current;
        }

        return $this->bindTableItem($node, $scope, $writeTargets);
    }

    /**
     * Binds one table reference item (single table, join, derived table, parenthesized join, or legacy 5.x wrapper).
     */
    public function bindTableItem(Node $node, Scope $scope, bool $writeTargets = false): Scope
    {
        return match ($node->name) {
            'single_table', 'table_ref' => $this->bindSingleTable($node, $scope, $writeTargets),
            'derived_table' => $this->bindDerivedTable($node, $scope),
            'joined_table', 'join_table' => $this->bindJoinedTable($node, $scope, $writeTargets),
            'table_reference', 'table_factor', 'joined_table_parens', 'single_table_parens', 'join_table_list', 'derived_table_list', 'esc_table_ref', 'esc_table_reference', 'table_reference_list_parens' => $this->bindWrapper($node, $scope, $writeTargets),
            'table_ident' => $this->bindBareTableIdent($node, $scope, null, $writeTargets),
            'table_function' => $this->bindJsonTable($node, $scope),
            default => $this->bindWrapper($node, $scope, $writeTargets),
        };
    }

    /**
     * Unwraps transparent FROM/JOIN grammar wrapper nodes (including legacy 5.6/5.7 wrappers).
     */
    public function bindWrapper(Node $node, Scope $scope, bool $writeTargets): Scope
    {
        $tableFunction = NameCodec::firstChild($node, ['table_function']);
        if ($node->name === 'table_factor' && $tableFunction !== null) {
            return $this->bindJsonTable($tableFunction, $scope);
        }
        if ($node->name === 'table_factor' && NameCodec::firstChild($node, ['select_derived_union']) !== null) {
            return $this->selectBinder->legacyBinder()->bindParenthesizedFactor($node, $scope, $writeTargets);
        }
        if ($node->name === 'table_factor' && NameCodec::firstChild($node, ['table_subquery', 'subquery']) !== null) {
            return $this->bindDerivedTable($node, $scope);
        }
        if ($node->name === 'table_factor' && NameCodec::firstChild($node, ['table_ident']) !== null) {
            return $this->bindSingleTable($node, $scope, $writeTargets);
        }
        $current = $scope;
        foreach ($node->children as $child) {
            if (!$child instanceof Node) {
                continue;
            }
            if (in_array($child->name, ['table_reference_list', 'table_reference', 'table_factor', 'single_table', 'single_table_parens', 'derived_table', 'joined_table', 'joined_table_parens', 'table_reference_list_parens', 'join_table_list', 'derived_table_list', 'esc_table_ref', 'esc_table_reference', 'join_table', 'table_ref', 'table_ident'], true)) {
                $current = $this->bindFromClause($child, $current, $writeTargets);
            }
        }

        return $current;
    }

    /**
     * Binds a `single_table` or legacy `table_ref` node against CTEs and the catalog.
     */
    public function bindSingleTable(Node $node, Scope $scope, bool $writeTargets): Scope
    {
        $tableIdent = NameCodec::firstChild($node, ['table_ident']);
        if ($tableIdent === null) {
            return $this->bindWrapper($node, $scope, $writeTargets);
        }
        $aliasNode = NameCodec::firstChild($node, ['opt_table_alias', 'table_alias']);
        $alias = $aliasNode !== null ? NameCodec::alias($aliasNode) : null;

        return $this->bindBareTableIdent($tableIdent, $scope, $alias, $writeTargets);
    }

    /**
     * Resolves a `table_ident` node with an optional alias against visible CTEs and the catalog.
     */
    public function bindBareTableIdent(Node $tableIdent, Scope $scope, ?string $alias, bool $writeTargets): Scope
    {
        $qname = NameCodec::qualifiedTableName($tableIdent);
        $span = NameCodec::spanOf($tableIdent);
        $effectiveAlias = $alias ?? $qname->name;
        if ($scope->hasLocalAlias($effectiveAlias)) {
            $this->builder->addError(DiagnosticCode::DuplicateAlias, sprintf("Not unique table/alias: '%s'.", $effectiveAlias), $span);
        }
        if ($qname->schema === null) {
            $cte = $scope->findCte($qname->name);
            if ($cte !== null) {
                $ref = new TableReference($span, $qname, $alias, TableResolutionKind::CommonTable, null, $cte, false, $scope->scopeId);
                $this->builder->addTable($ref);

                return $scope->withRelation(new VisibleRelation($effectiveAlias, $cte->shape, $ref));
            }
        }
        $lookup = $scope->catalog->resolve($qname);
        if ($lookup->declaration !== null) {
            $ref = new TableReference($span, $qname, $alias, TableResolutionKind::Declared, $lookup->declaration, null, $writeTargets, $scope->scopeId);
            $this->builder->addTable($ref);

            return $scope->withRelation(new VisibleRelation($effectiveAlias, VisibleRelation::shapeOf($lookup->declaration), $ref, false, $lookup->declaration));
        }
        if ($lookup->kind === TableResolutionKind::Missing) {
            $ref = new TableReference($span, $qname, $alias, TableResolutionKind::Missing, null, null, $writeTargets, $scope->scopeId);
            $this->builder->addTable($ref);
            $this->builder->addError(DiagnosticCode::UnknownTable, sprintf("Table '%s' doesn't exist.", $qname->toString()), $span);

            return $scope->withRelation(new VisibleRelation($effectiveAlias, new RowShape([], false), $ref));
        }
        $ref = new TableReference($span, $qname, $alias, $lookup->kind, null, null, $writeTargets, $scope->scopeId);
        $this->builder->addTable($ref);

        return $scope->withRelation(new VisibleRelation($effectiveAlias, new RowShape([], false), $ref));
    }

    /**
     * Binds a derived subquery table `[LATERAL] (SELECT ...) [AS] alias [(col_list)]`.
     *
     * A `LATERAL` subquery sees the relations of `$lateralScope` (by default `$scope`): the tables before it in the
     * same FROM clause, a join's left operand included.
     */
    public function bindDerivedTable(Node $node, Scope $scope, ?Scope $lateralScope = null): Scope
    {
        $subquery = NameCodec::firstChild($node, ['table_subquery', 'subquery', 'select_init', 'query_expression_parens']);
        $lateral = self::isLateral($node);
        $aliasNode = NameCodec::firstChild($node, ['opt_table_alias', 'table_alias', 'ident']);
        $alias = $aliasNode !== null ? (NameCodec::alias($aliasNode) ?? '') : '';
        $bodyNode = $subquery !== null ? NameCodec::unwrapQueryBody($subquery) : $node;
        $derivedScopeId = $this->builder->openScope(
            QueryScopeKind::DerivedTable,
            NameCodec::spanOf($bodyNode),
            $scope->scopeId,
            $alias !== '' ? $alias : null,
        );
        $subScope = $lateral ? ($lateralScope ?? $scope)->child($derivedScopeId) : $scope->withoutSiblings($derivedScopeId);
        $shape = $subquery !== null ? ($this->selectBinder->bindQuery($subquery, $subScope) ?? new RowShape([], false)) : new RowShape([], false);
        $colAliases = $this->cteBinder->extractDerivedColumns($node);
        $finalShape = $this->cteBinder->applyColumnAliases($shape, $colAliases);
        $this->cteBinder->checkDuplicateColumns($finalShape, NameCodec::spanOf($node));
        if ($alias !== '' && $scope->hasLocalAlias($alias)) {
            $this->builder->addError(DiagnosticCode::DuplicateAlias, sprintf("Not unique table/alias: '%s'.", $alias), NameCodec::spanOf($node));
        }

        return $scope->withRelation(new VisibleRelation($alias, $finalShape));
    }

    /**
     * Binds a `table_function` node, `JSON_TABLE(expr, path COLUMNS (...)) AS alias`, into a scope.
     *
     * The relation is named by its alias and exposes the columns of its `COLUMNS` clause, nested paths included. The
     * JSON argument is bound against `$argumentScope` (by default `$scope`): MySQL lets it reference the tables before
     * it in the same FROM clause, a join's left operand included, as a lateral reference.
     */
    public function bindJsonTable(Node $node, Scope $scope, ?Scope $argumentScope = null): Scope
    {
        $expr = NameCodec::firstChild($node, ['expr']);
        if ($expr !== null) {
            $this->exprBinder->bind($expr, $argumentScope ?? $scope);
        }
        $aliasNode = NameCodec::firstChild($node, ['opt_table_alias', 'table_alias']);
        $alias = $aliasNode !== null ? (NameCodec::alias($aliasNode) ?? '') : '';
        $columns = NameCodec::firstChild($node, ['columns_clause']);
        $relation = VisibleRelation::jsonTable($alias, $columns);
        $this->cteBinder->checkDuplicateColumns($relation->shape, NameCodec::spanOf($node));
        if ($alias !== '' && $scope->hasLocalAlias($alias)) {
            $this->builder->addError(DiagnosticCode::DuplicateAlias, sprintf("Not unique table/alias: '%s'.", $alias), NameCodec::spanOf($node));
        }

        return $scope->withRelation($relation);
    }

    /**
     * Finds the lateral table factor a join operand consists of, through its table reference wrappers: a
     * `JSON_TABLE` (`table_function`) or a `LATERAL` derived table, whose body may reference the left operand.
     */
    public static function lateralFactorOf(Node $operand): ?Node
    {
        if ($operand->name === 'table_function' || ($operand->name === 'derived_table' && self::isLateral($operand))) {
            return $operand;
        }
        if (!in_array($operand->name, ['table_reference', 'table_factor', 'esc_table_reference'], true)) {
            return null;
        }
        $nodes = array_values(array_filter($operand->children, static fn (Node|Token $child): bool => $child instanceof Node));

        return count($nodes) === 1 ? self::lateralFactorOf($nodes[0]) : null;
    }

    /**
     * Reports whether a derived table is written `LATERAL`; a `LATERAL` inside its subquery does not count.
     */
    public static function isLateral(Node $derived): bool
    {
        foreach ($derived->children as $child) {
            if ($child instanceof Token && strtoupper($child->text) === 'LATERAL') {
                return true;
            }
        }

        return false;
    }

    /**
     * Binds a `joined_table` or legacy `join_table` node, applying outer-join nullability and ON/USING clauses.
     */
    public function bindJoinedTable(Node $node, Scope $scope, bool $writeTargets): Scope
    {
        $operands = [];
        $onExpr = null;
        $usingList = null;
        foreach ($node->children as $child) {
            if (!$child instanceof Node) {
                continue;
            }
            if (in_array($child->name, ['table_reference', 'table_factor', 'esc_table_ref', 'join_table', 'table_ref', 'single_table', 'derived_table'], true)) {
                $operands[] = $child;
            } elseif ($child->name === 'expr') {
                $onExpr = $child;
            } elseif (in_array($child->name, ['using_list', 'simple_ident_list'], true)) {
                $usingList = $child;
            }
        }
        if (count($operands) < 2) {
            return $this->bindWrapper($node, $scope, $writeTargets);
        }
        $leftJoin = NameCodec::hasKeyword($node, 'LEFT');
        $rightJoin = NameCodec::hasKeyword($node, 'RIGHT');
        $naturalJoin = NameCodec::hasKeyword($node, 'NATURAL');
        $leftScope = $this->bindTableItem($operands[0], $scope, $writeTargets);
        if ($rightJoin) {
            $leftScope = $leftScope->withAllRelationsNullable();
        }
        $rightOnly = $this->bindRightOperand($operands[1], $scope, $rightJoin ? $scope->withoutSiblings() : $leftScope, $writeTargets);
        if ($leftJoin) {
            $rightOnly = $rightOnly->withAllRelationsNullable();
        }
        $coalesced = [];
        if ($usingList !== null) {
            $coalesced = $this->bindUsingColumns($usingList, $leftScope, $rightOnly);
        } elseif ($naturalJoin) {
            $coalesced = $this->commonColumnNames($leftScope, $rightOnly);
        }
        $combined = $leftScope;
        foreach ($rightOnly->relations as $rel) {
            $combined = $combined->withRelation($rel->hidingUnqualified($coalesced));
        }
        if ($onExpr !== null) {
            $this->exprBinder->bind($onExpr, $combined);
        }

        return $combined;
    }

    /**
     * Binds the right operand of a join into a scope of its own relations, the ones `USING`, `NATURAL` and outer-join
     * nullability apply to. A `JSON_TABLE` or `LATERAL` derived table there reads the relations of `$lateralScope`:
     * the left operand's, except in a `RIGHT JOIN`, where MySQL rejects such a reference.
     */
    public function bindRightOperand(Node $operand, Scope $scope, Scope $lateralScope, bool $writeTargets): Scope
    {
        $rightScope = new Scope($scope->catalog, $scope->ctes, [], $scope->parent, $scope->scopeId, $scope->derivedIgnoresDatabase);
        $lateral = self::lateralFactorOf($operand);

        return match ($lateral?->name) {
            'table_function' => $this->bindJsonTable($lateral, $rightScope, $lateralScope),
            'derived_table' => $this->bindDerivedTable($lateral, $rightScope, $lateralScope),
            default => $this->bindTableItem($operand, $rightScope, $writeTargets),
        };
    }

    /**
     * Computes lowercase column names shared between left and right sides of a `NATURAL JOIN`.
     *
     * @return array<string, true>
     */
    public function commonColumnNames(Scope $leftScope, Scope $rightScope): array
    {
        $leftCols = [];
        foreach ($leftScope->relations as $rel) {
            foreach ($rel->shape->fields as $field) {
                if ($field->name !== null) {
                    $leftCols[strtolower($field->name)] = true;
                }
            }
        }
        $common = [];
        foreach ($rightScope->relations as $rel) {
            foreach ($rel->shape->fields as $field) {
                if ($field->name === null) {
                    continue;
                }
                $lower = strtolower($field->name);
                if (isset($leftCols[$lower])) {
                    $common[$lower] = true;
                }
            }
        }

        return $common;
    }

    /**
     * Binds column names listed in a `USING (col1, col2)` join clause against both join sides.
     *
     * @return array<string, true> Lowercase names of coalesced USING columns.
     */
    public function bindUsingColumns(Node $usingList, Scope $leftScope, Scope $rightScope): array
    {
        $coalesced = [];
        $list = NameCodec::firstChild($usingList, ['ident_string_list', 'simple_ident_list']) ?? $usingList;
        foreach (NameCodec::flattenList($list, ['ident']) as $ident) {
            $col = NameCodec::ident($ident);
            $coalesced[strtolower($col)] = true;
            $span = NameCodec::spanOf($ident);
            foreach ([$leftScope, $rightScope] as $side) {
                $res = $side->resolveUnqualifiedColumn($col);
                if ($res['status'] === 'unique' && $res['relation'] !== null && $res['field'] !== null) {
                    $this->builder->addColumn(new ColumnReference(
                        $span,
                        null,
                        $col,
                        $res['relation']->resolutionKindFor($col),
                        $res['relation']->tableDecl,
                        $res['field']->sourceColumn,
                        $res['field']->type,
                        $res['field']->nullability,
                        $side->scopeId,
                    ));
                } elseif ($res['status'] === 'missing' && $side->catalog->complete) {
                    $this->builder->addColumn(new ColumnReference($span, null, $col, ColumnResolutionKind::Missing, null, null, TypeHint::unknown(), Nullability::Unknown, $side->scopeId));
                    $this->builder->addError(DiagnosticCode::UnknownColumn, sprintf("Unknown column '%s' in USING clause.", $col), $span);
                }
            }
        }

        return $coalesced;
    }
}
