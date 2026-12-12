<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\PostgreSql\Lowering\Binder;

use function array_map;
use function array_merge;
use function array_slice;
use function count;

use SqlParser\Parser\Node;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\QueryScopeKind;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Platform\PostgreSql\Lowering\NameCodec;
use SqlSemantics\Platform\PostgreSql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\QualifiedName;
use SqlSemantics\Span;

/**
 * Binds PostgreSQL `FROM` clauses, `JOIN` trees, derived subqueries, and table functions into a `Scope`.
 *
 * @visibility SqlSemantics\Platform\PostgreSql\Lowering
 */
final class FromBinder
{
    /**
     * Binds a `from_clause` or `from_list` node and returns the extended scope.
     */
    public static function bindFromClause(Node $fromClause, Scope $scope, StatementAnalysisBuilder $builder, string $sql): Scope
    {
        $list = $fromClause->name === 'from_list' ? $fromClause : NameCodec::childNode($fromClause, 'from_list');
        if ($list === null) {
            return $scope;
        }
        $current = $scope;
        foreach (self::collectTableRefs($list) as $tableRef) {
            $current = self::bindTableRef($tableRef, $current, $builder, $sql);
        }

        return $current;
    }

    /**
     * Binds a single `table_ref` node (base table/CTE, derived table, join tree, or function table).
     */
    public static function bindTableRef(Node $tableRef, Scope $scope, StatementAnalysisBuilder $builder, string $sql): Scope
    {
        $joined = NameCodec::childNode($tableRef, 'joined_table');
        if ($joined !== null) {
            return self::bindJoinedTable($joined, $scope, $builder, $sql);
        }
        $relExpr = NameCodec::childNode($tableRef, 'relation_expr');
        if ($relExpr !== null) {
            return self::bindRelationRef($relExpr, NameCodec::childNode($tableRef, 'opt_alias_clause'), $scope, $builder);
        }
        $subSelect = NameCodec::childNode($tableRef, 'select_with_parens');
        if ($subSelect !== null) {
            return self::bindDerivedTable($tableRef, $subSelect, $scope, $builder, $sql);
        }
        $funcTable = NameCodec::childNode($tableRef, 'func_table');
        if ($funcTable !== null) {
            return self::bindFuncTable($tableRef, $funcTable, $scope, $builder, $sql);
        }
        $nested = NameCodec::childNode($tableRef, 'table_ref');
        if ($nested !== null) {
            return self::bindTableRef($nested, $scope, $builder, $sql);
        }

        return $scope;
    }

    /**
     * Resolves a relation name against CTEs and the schema catalog, recording its `TableReference`.
     *
     * @return array{TableReference, VisibleRelation}
     */
    public static function resolveRelation(QualifiedName $qname, ?string $alias, Span $span, Scope $scope, StatementAnalysisBuilder $builder, bool $writeTarget): array
    {
        $visibleAlias = $alias ?? $qname->name;
        if (!$writeTarget && $qname->schema === null) {
            $cte = $scope->findCte($qname->name);
            if ($cte !== null) {
                $ref = new TableReference($span, $qname, $alias, TableResolutionKind::CommonTable, null, $cte, false, $scope->scopeId);
                $builder->addTable($ref);

                return [$ref, new VisibleRelation($visibleAlias, $cte->shape, $ref, false, null)];
            }
        }
        $lookup = $scope->catalog->resolve($qname);
        if ($lookup->kind === TableResolutionKind::Declared && $lookup->declaration !== null) {
            $ref = new TableReference($span, $qname, $alias, TableResolutionKind::Declared, $lookup->declaration, null, $writeTarget, $scope->scopeId);
            $builder->addTable($ref);

            return [$ref, new VisibleRelation($visibleAlias, VisibleRelation::shapeOf($lookup->declaration), $ref, false, $lookup->declaration)];
        }
        $ref = new TableReference($span, $qname, $alias, $lookup->kind, null, null, $writeTarget, $scope->scopeId);
        $builder->addTable($ref);
        if ($lookup->kind === TableResolutionKind::Missing) {
            $builder->addError(DiagnosticCode::UnknownTable, 'Relation "' . $qname->toString() . '" does not exist', $span);
        } elseif ($lookup->kind === TableResolutionKind::Ambiguous) {
            $builder->addError(DiagnosticCode::AmbiguousTable, 'Relation "' . $qname->toString() . '" is ambiguous', $span);
        }

        return [$ref, new VisibleRelation($visibleAlias, new RowShape([], false), $ref, false, null)];
    }

    /**
     * Extracts `[alias, columnAliases]` from an `opt_alias_clause` or `alias_clause` node.
     *
     * @return array{?string, list<string>}
     */
    public static function extractAlias(?Node $optAlias): array
    {
        if ($optAlias === null) {
            return [null, []];
        }
        $clause = $optAlias->name === 'alias_clause' ? $optAlias : NameCodec::childNode($optAlias, 'alias_clause');
        if ($clause === null) {
            return [null, []];
        }
        $idNode = NameCodec::childNode($clause, 'ColId');
        $alias = $idNode !== null ? NameCodec::extractName($idNode) : null;
        $colAliases = [];
        $nameList = NameCodec::childNode($clause, 'name_list');
        if ($nameList !== null) {
            foreach ($nameList->find('name') as $nameNode) {
                $colAliases[] = NameCodec::extractName($nameNode);
            }
        }

        return [$alias, $colAliases];
    }

    /**
     * Binds a `relation_expr` + `opt_alias_clause` pair into `$scope`.
     */
    public static function bindRelationRef(Node $relExpr, ?Node $optAlias, Scope $scope, StatementAnalysisBuilder $builder): Scope
    {
        $qname = NameCodec::qualifiedName($relExpr);
        [$alias, $colAliases] = self::extractAlias($optAlias);
        $span = NameCodec::spanOf($relExpr);
        [, $visible] = self::resolveRelation($qname, $alias, $span, $scope, $builder, false);
        if ($colAliases !== []) {
            $visible = self::applyColumnAliases($visible, $colAliases);
        }
        if ($visible->alias !== '' && $scope->hasLocalAlias($visible->alias)) {
            $builder->addError(DiagnosticCode::DuplicateAlias, 'Table name "' . $visible->alias . '" specified more than once', $span);
        }

        return $scope->withRelation($visible);
    }

    /**
     * Binds a derived subquery table (`(SELECT ...) AS alias`) into `$scope`.
     */
    public static function bindDerivedTable(Node $tableRef, Node $subSelect, Scope $scope, StatementAnalysisBuilder $builder, string $sql): Scope
    {
        $isLateral = NameCodec::hasToken($tableRef, 'LATERAL_P');
        [$alias, $colAliases] = self::extractAlias(NameCodec::childNode($tableRef, 'opt_alias_clause'));
        $bodySpan = NameCodec::spanOf(NameCodec::unwrapSelectBody($subSelect));
        $derivedScopeId = $builder->openScope(QueryScopeKind::DerivedTable, $scope->scopeId, $bodySpan, $alias);
        $subScope = $isLateral ? $scope->child($derivedScopeId) : $scope->withoutSiblings($derivedScopeId);
        $shape = SelectBinder::bindSelect($subSelect, $subScope, $builder, $sql);
        $visibleAlias = $alias ?? '';
        $visible = new VisibleRelation($visibleAlias, $shape, null, false, null);
        if ($colAliases !== []) {
            $visible = self::applyColumnAliases($visible, $colAliases);
        }
        if ($visibleAlias !== '' && $scope->hasLocalAlias($visibleAlias)) {
            $builder->addError(DiagnosticCode::DuplicateAlias, 'Table name "' . $visibleAlias . '" specified more than once', NameCodec::spanOf($tableRef));
        }

        return $scope->withRelation($visible);
    }

    /**
     * Binds a `func_table` (`FROM unnest(...)`, `generate_series(...)`) into `$scope`.
     */
    public static function bindFuncTable(Node $tableRef, Node $funcTable, Scope $scope, StatementAnalysisBuilder $builder, string $sql): Scope
    {
        ExprBinder::bind($funcTable, $scope, $builder, $sql);
        $aliasNode = NameCodec::childNode($tableRef, 'func_alias_clause') ?? NameCodec::childNode($tableRef, 'opt_alias_clause');
        [$alias] = self::extractAlias($aliasNode);
        $visibleAlias = $alias ?? '';

        return $scope->withRelation(new VisibleRelation($visibleAlias, new RowShape([], false), null, false, null));
    }

    /**
     * Binds a `joined_table` subtree, propagating outer-join nullability, coalescing `USING`/`NATURAL` columns, and binding `ON` qualifiers.
     */
    public static function bindJoinedTable(Node $joined, Scope $scope, StatementAnalysisBuilder $builder, string $sql): Scope
    {
        $refs = NameCodec::childNodes($joined, 'table_ref');
        if (count($refs) < 2) {
            $inner = NameCodec::childNode($joined, 'joined_table');

            return $inner !== null ? self::bindJoinedTable($inner, $scope, $builder, $sql) : $scope;
        }
        $jt = NameCodec::childNode($joined, 'join_type');
        $isLeft = $jt !== null && NameCodec::hasToken($jt, 'LEFT');
        $isRight = $jt !== null && NameCodec::hasToken($jt, 'RIGHT');
        $isFull = $jt !== null && NameCodec::hasToken($jt, 'FULL');
        $baseCount = count($scope->relations);
        $leftScope = self::bindTableRef($refs[0], $scope, $builder, $sql);
        $leftRels = array_slice($leftScope->relations, $baseCount);
        if ($isRight || $isFull) {
            $leftRels = array_map(static fn (VisibleRelation $rel): VisibleRelation => $rel->asNullable(), $leftRels);
        }
        $rightInputScope = new Scope($scope->catalog, $scope->ctes, array_merge(array_slice($scope->relations, 0, $baseCount), $leftRels), $scope->parent, $scope->scopeId);
        $rightAfterScope = self::bindTableRef($refs[1], $rightInputScope, $builder, $sql);
        $rightRels = array_slice($rightAfterScope->relations, count($rightInputScope->relations));
        if ($isLeft || $isFull) {
            $rightRels = array_map(static fn (VisibleRelation $rel): VisibleRelation => $rel->asNullable(), $rightRels);
        }
        $qual = NameCodec::childNode($joined, 'join_qual');
        $coalescedCols = JoinCoalescer::extractCoalescedColumns($joined, $qual, $leftRels, $rightRels, $scope->catalog, $builder);
        $combinedRels = JoinCoalescer::assembleJoinedRelations(array_slice($scope->relations, 0, $baseCount), $leftRels, $rightRels, $coalescedCols, $isRight, $isFull, $qual);
        $combined = new Scope($scope->catalog, $scope->ctes, $combinedRels, $scope->parent, $scope->scopeId);
        if ($qual !== null && NameCodec::childNode($qual, 'a_expr') !== null) {
            self::bindJoinQual($qual, $combined, $builder, $sql);
        }

        return $combined;
    }

    /**
     * Binds a `join_qual` node (`ON expr` or `USING (col, ...)`).
     */
    public static function bindJoinQual(Node $qual, Scope $scope, StatementAnalysisBuilder $builder, string $sql): void
    {
        $expr = NameCodec::childNode($qual, 'a_expr');
        if ($expr !== null) {
            ExprBinder::bind($expr, $scope, $builder, $sql);

            return;
        }
        $nameList = NameCodec::childNode($qual, 'name_list');
        if ($nameList !== null) {
            foreach ($nameList->find('name') as $nameNode) {
                $col = NameCodec::extractName($nameNode);
                $res = $scope->resolveUnqualifiedColumn($col);
                if ($res['status'] === 'missing') {
                    $builder->addError(DiagnosticCode::UnknownColumn, 'USING column "' . $col . '" does not exist', NameCodec::spanOf($nameNode));
                }
            }
        }
    }

    /**
     * Collects all top-level `table_ref` nodes from a left-recursive `from_list`.
     *
     * @return list<Node>
     */
    public static function collectTableRefs(Node $fromList): array
    {
        $result = [];
        foreach ($fromList->children as $child) {
            if (!$child instanceof Node) {
                continue;
            }
            if ($child->name === 'from_list') {
                foreach (self::collectTableRefs($child) as $nested) {
                    $result[] = $nested;
                }
            } elseif ($child->name === 'table_ref') {
                $result[] = $child;
            }
        }

        return $result;
    }

    /**
     * Applies explicit column aliases from `AS alias(c1, c2)` to a visible relation's shape.
     *
     * @param list<string> $colAliases
     */
    public static function applyColumnAliases(VisibleRelation $rel, array $colAliases): VisibleRelation
    {
        $fields = [];
        $count = count($rel->shape->fields);
        for ($i = 0; $i < $count; ++$i) {
            $orig = $rel->shape->fields[$i];
            $name = $colAliases[$i] ?? $orig->name;
            $fields[] = new Field($name, $orig->span, $orig->type, $orig->nullability, $orig->sourceTable, $orig->sourceColumn, $orig->fromStar, $orig->qualifier);
        }

        return new VisibleRelation($rel->alias, new RowShape($fields, $rel->shape->complete), $rel->tableRef, $rel->nullable, $rel->tableDecl);
    }
}
