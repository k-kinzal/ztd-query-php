<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Lowering\Helper;

use function count;

use SqlParser\Parser\Node;
use SqlSemantics\Overlay\Binding\CteDefinition;
use SqlSemantics\Overlay\Binding\Field;
use SqlSemantics\Overlay\Binding\RowShape;
use SqlSemantics\Overlay\Diagnostic\DiagnosticCode;
use SqlSemantics\Overlay\Nullability;
use SqlSemantics\Overlay\TypeHint;
use SqlSemantics\Platform\MySql\Lowering\NameCodec;
use SqlSemantics\Platform\MySql\Lowering\OverlayBuilder;
use SqlSemantics\Platform\MySql\Lowering\Scope;
use SqlSemantics\Platform\MySql\Lowering\SelectBinder;

/**
 * Binds MySQL `WITH [RECURSIVE]` CTE clauses into the active lexical scope.
 *
 * @visibility SqlSemantics\Platform\MySql\Lowering
 */
final class CteBinder
{
    /**
     * Creates a CTE binder backed by the shared overlay builder and query binder.
     *
     * @param OverlayBuilder $builder      Accumulator for CTE definitions.
     * @param SelectBinder   $selectBinder Query binder for CTE bodies.
     */
    public function __construct(
        private readonly OverlayBuilder $builder,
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
        foreach (NameCodec::flattenList($list, ['common_table_expr']) as $cteNode) {
            $currentScope = $this->bindOneCte($cteNode, $currentScope, $recursive);
        }

        return $currentScope;
    }

    /**
     * Binds one `common_table_expr` node and registers it in the scope and overlay builder.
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
        $bodySpan = $subquery !== null ? NameCodec::spanOf($subquery) : $span;
        if ($recursive) {
            $seedFields = [];
            foreach ($colAliases as $colAlias) {
                $seedFields[] = new Field($colAlias, $span, TypeHint::unknown(), Nullability::Unknown);
            }
            $seedShape = new RowShape($seedFields, $colAliases !== []);
            $bodyScope = $scope->withCte(new CteDefinition($span, $bodySpan, $name, true, $colAliases, $seedShape));
        }
        $shape = $subquery !== null ? ($this->selectBinder->bindQuery($subquery, $bodyScope->child()) ?? new RowShape([], false)) : new RowShape([], false);
        if ($colAliases !== [] && $shape->complete && count($colAliases) !== count($shape->fields)) {
            $this->builder->addError(
                DiagnosticCode::ColumnCountMismatch,
                sprintf("CTE '%s' column list has %d column(s) but query produces %d.", $name, count($colAliases), count($shape->fields)),
                $span,
            );
        }
        $finalShape = $this->applyColumnAliases($shape, $colAliases);
        $cte = new CteDefinition($span, $bodySpan, $name, $recursive, $colAliases, $finalShape);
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
                $orig !== null ? $orig->span : new \SqlSemantics\Overlay\Span(0, 0),
                $orig !== null ? $orig->type : TypeHint::unknown(),
                $orig !== null ? $orig->nullability : Nullability::Unknown,
                $orig?->sourceTable,
                $orig?->sourceColumn,
            );
        }

        return new RowShape($fields, count($aliases) >= count($shape->fields) && $shape->complete);
    }
}
