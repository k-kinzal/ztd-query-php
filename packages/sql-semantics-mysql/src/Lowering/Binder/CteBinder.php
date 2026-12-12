<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Lowering\Binder;

use function count;
use function sprintf;

use SqlParser\Parser\Node;
use SqlSemantics\Binding\CteDefinition;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\QueryScopeKind;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Binding\WithClause;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\MySql\Lowering\NameCodec;
use SqlSemantics\Platform\MySql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\StatementKind;
use SqlSemantics\TypeHint;

/**
 * Binds MySQL `WITH [RECURSIVE]` CTE clauses into the active lexical scope.
 *
 * @visibility SqlSemantics\Platform\MySql\Lowering
 */
final class CteBinder
{
    /**
     * Creates a CTE binder backed by the shared statement analysis builder and query binder.
     *
     * @param StatementAnalysisBuilder $builder      Accumulator for CTE definitions.
     * @param SelectBinder   $selectBinder Query binder for CTE bodies.
     */
    public function __construct(
        private readonly StatementAnalysisBuilder $builder,
        private readonly SelectBinder $selectBinder,
    ) {
    }

    /**
     * Binds an `opt_with_clause` or `with_clause` node and returns the extended scope.
     */
    public function bindWithClause(Node $node, Scope $scope): Scope
    {
        $withClause = $node->name === 'with_clause' ? $node : NameCodec::firstChild($node, ['with_clause']);
        if ($withClause === null) {
            return $scope;
        }
        $recursive = NameCodec::hasKeyword($withClause, 'RECURSIVE');
        $list = NameCodec::firstChild($withClause, ['with_list']);
        if ($list === null) {
            return $scope;
        }
        $currentScope = $scope;
        $boundCtes = [];
        foreach (NameCodec::flattenList($list, ['common_table_expr']) as $cteNode) {
            $before = count($this->builder->ctes);
            $currentScope = $this->bindOneCte($cteNode, $currentScope, $recursive);
            if (count($this->builder->ctes) > $before) {
                $boundCtes[] = $this->builder->ctes[count($this->builder->ctes) - 1];
            }
        }
        $this->builder->addWithClause(new WithClause(
            NameCodec::spanOf($withClause),
            $recursive,
            $boundCtes,
            $scope->scopeId,
        ));

        return $currentScope;
    }

    /**
     * Binds one `common_table_expr` node and registers it in the scope and statement analysis builder.
     */
    public function bindOneCte(Node $cteNode, Scope $scope, bool $recursive): Scope
    {
        $identNode = NameCodec::firstChild($cteNode, ['ident']);
        if ($identNode === null) {
            return $scope;
        }
        $name = NameCodec::ident($identNode);
        $span = NameCodec::spanOf($cteNode);
        $colAliases = $this->extractDerivedColumns($cteNode);
        $bodyScope = $scope;
        $subquery = NameCodec::firstChild($cteNode, ['table_subquery', 'subquery']);
        $bodyNode = $subquery !== null ? NameCodec::unwrapQueryBody($subquery) : null;
        $bodySpan = $bodyNode !== null ? NameCodec::spanOf($bodyNode) : $span;
        $cteScopeId = $this->builder->openScope(QueryScopeKind::CommonTable, $bodySpan, $scope->scopeId, $name);
        if ($recursive) {
            $seedFields = [];
            foreach ($colAliases as $colAlias) {
                $seedFields[] = new Field($colAlias, $span, TypeHint::unknown(), Nullability::Unknown);
            }
            $seedShape = new RowShape($seedFields, $colAliases !== []);
            $bodyScope = $scope->withCte(new CteDefinition($span, $bodySpan, $name, true, $colAliases, $seedShape, StatementKind::Select, $cteScopeId));
        }
        $shape = $subquery !== null ? ($this->selectBinder->bindQuery($subquery, $bodyScope->child($cteScopeId)) ?? new RowShape([], false)) : new RowShape([], false);
        if ($colAliases !== [] && $shape->complete && count($colAliases) !== count($shape->fields)) {
            $this->builder->addError(
                DiagnosticCode::ColumnCountMismatch,
                sprintf("CTE '%s' column list has %d column(s) but query produces %d.", $name, count($colAliases), count($shape->fields)),
                $span,
            );
        }
        $finalShape = $this->applyColumnAliases($shape, $colAliases);
        $this->checkDuplicateColumns($finalShape, $span);
        $cte = new CteDefinition($span, $bodySpan, $name, $recursive, $colAliases, $finalShape, StatementKind::Select, $cteScopeId);
        $this->builder->addCte($cte);

        return $scope->withCte($cte);
    }

    /**
     * Extracts explicit CTE or derived-table column alias names from `opt_derived_column_list`.
     *
     * @return list<string>
     */
    public function extractDerivedColumns(Node $node): array
    {
        $optList = NameCodec::firstChild($node, ['opt_derived_column_list']);
        if ($optList === null) {
            return [];
        }
        $identList = NameCodec::firstChild($optList, ['simple_ident_list']);
        if ($identList === null) {
            return [];
        }
        $cols = [];
        foreach (NameCodec::flattenList($identList, ['ident']) as $ident) {
            $cols[] = NameCodec::ident($ident);
        }

        return $cols;
    }

    /**
     * Renames a `RowShape`'s fields using an explicit column alias list when provided.
     *
     * @param list<string> $aliases
     */
    public function applyColumnAliases(RowShape $shape, array $aliases): RowShape
    {
        if ($aliases === []) {
            return $shape;
        }
        $fields = [];
        foreach ($aliases as $index => $alias) {
            $orig = $shape->fields[$index] ?? null;
            $fields[] = new Field(
                $alias,
                $orig !== null ? $orig->span : new \SqlSemantics\Span(0, 0),
                $orig !== null ? $orig->type : TypeHint::unknown(),
                $orig !== null ? $orig->nullability : Nullability::Unknown,
                $orig?->sourceTable,
                $orig?->sourceColumn,
            );
        }

        return new RowShape($fields, count($aliases) >= count($shape->fields) && $shape->complete);
    }

    /**
     * Reports a column name that a derived table, CTE, or view would carry twice.
     *
     * MySQL rejects such a relation with error 1060 ("Duplicate column name"); names compare ignoring case, and only
     * the first repeated name is reported, as the server does.
     */
    public function checkDuplicateColumns(RowShape $shape, \SqlSemantics\Span $span): void
    {
        $names = [];
        foreach ($shape->fields as $field) {
            if ($field->name !== null) {
                $names[] = $field->name;
            }
        }
        $duplicate = NameCodec::firstDuplicate($names);
        if ($duplicate !== null) {
            $this->builder->addError(DiagnosticCode::DuplicateColumn, sprintf("Duplicate column name '%s'.", $duplicate), $span);
        }
    }
}
