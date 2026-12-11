<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\Sqlite\Lowering\Binder;

use function array_slice;
use function count;

use SqlParser\Parser\Node;
use SqlSemantics\Binding\CteDefinition;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\QueryScopeKind;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Binding\WithClause;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\Sqlite\Lowering\NameCodec;
use SqlSemantics\Platform\Sqlite\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Span;
use SqlSemantics\StatementKind;
use SqlSemantics\TypeHint;

/**
 * Binds SQLite `WITH` / `WITH RECURSIVE` CTE clauses and column alias lists.
 *
 * @visibility SqlSemantics\Platform\Sqlite\Lowering
 */
final class CteBinder
{
    /**
     * Binds a `with` clause attached to a DML statement and returns the extended scope.
     */
    public static function bindWithClause(Node $withNode, Scope $scope, StatementAnalysisBuilder $builder, string $sql): Scope
    {
        $wqList = NameCodec::childNode($withNode, 'wqlist');
        if ($wqList === null) {
            return $scope;
        }
        $recursive = NameCodec::hasToken($withNode, 'RECURSIVE');
        $before = count($builder->ctes);
        $nextScope = self::bindWqList($wqList, $recursive, $scope, $builder, $sql);
        $added = array_slice($builder->ctes, $before);
        if ($added !== []) {
            $builder->addWithClause(new WithClause(NameCodec::spanOf($withNode), $recursive, $added, $scope->id));
        }

        return $nextScope;
    }

    /**
     * Binds a left-recursive `wqlist` of CTE items.
     */
    public static function bindWqList(Node $wqList, bool $recursive, Scope $scope, StatementAnalysisBuilder $builder, string $sql): Scope
    {
        $prev = NameCodec::childNode($wqList, 'wqlist');
        if ($prev !== null) {
            $scope = self::bindWqList($prev, $recursive, $scope, $builder, $sql);
        }
        $item = NameCodec::childNode($wqList, 'wqitem');
        if ($item !== null) {
            $scope = self::bindWqItem($item, $recursive, $scope, $builder, $sql);
        }

        return $scope;
    }

    /**
     * Binds a single `wqitem` CTE definition.
     */
    public static function bindWqItem(Node $item, bool $recursive, Scope $scope, StatementAnalysisBuilder $builder, string $sql): Scope
    {
        $withNm = NameCodec::childNode($item, 'withnm');
        $name = $withNm !== null ? NameCodec::extractName($withNm) : '';
        $nameSpan = $withNm !== null ? NameCodec::spanOf($withNm) : NameCodec::spanOf($item);
        $colAliases = self::extractEidListNames(NameCodec::childNode($item, 'eidlist_opt'));
        $subSelect = NameCodec::childNode($item, 'select');
        $bodySpan = $subSelect !== null ? NameCodec::spanOf($subSelect) : $nameSpan;

        if ($scope->findCte($name) !== null) {
            $builder->addError(DiagnosticCode::DuplicateAlias, "Duplicate CTE name '{$name}'.", $nameSpan);
        }
        $bodyScopeId = $builder->openScope($scope->id, QueryScopeKind::CommonTable, $bodySpan);
        $bodyScope = $scope->child($bodyScopeId);
        if ($recursive) {
            $seedFields = [];
            foreach ($colAliases as $alias) {
                $seedFields[] = new Field($alias, $nameSpan, TypeHint::unknown(), Nullability::Unknown);
            }
            $seedShape = new RowShape($seedFields, $colAliases !== []);
            $bodyScope = $bodyScope->withCte(new CteDefinition($nameSpan, $bodySpan, $name, true, $colAliases, $seedShape, StatementKind::Select, $scope->id));
        }
        $shape = $subSelect !== null ? SelectBinder::bindSelect($subSelect, $bodyScope, $builder, $sql) : new RowShape([], false);
        $shape = self::applyColumnAliases($shape, $colAliases, $nameSpan, $builder, "CTE '{$name}'");
        $cte = new CteDefinition($nameSpan, $bodySpan, $name, $recursive, $colAliases, $shape, StatementKind::Select, $scope->id);
        $builder->addCte($cte);

        return $scope->withCte($cte);
    }

    /**
     * Extracts column names from an optional `eidlist_opt` node (used by CTEs and views).
     *
     * @return list<string>
     */
    public static function extractEidListNames(?Node $eidListOpt): array
    {
        if ($eidListOpt === null) {
            return [];
        }
        $eidList = NameCodec::childNode($eidListOpt, 'eidlist');
        if ($eidList === null) {
            return [];
        }
        $names = [];
        foreach (FromBinder::collectIdList($eidList) as $nm) {
            $names[] = NameCodec::extractName($nm);
        }

        return $names;
    }

    /**
     * Applies an explicit column alias list (e.g. CTE or VIEW column names) to a `RowShape`.
     *
     * @param list<string> $aliases
     */
    public static function applyColumnAliases(
        RowShape $shape,
        array $aliases,
        Span $span,
        StatementAnalysisBuilder $builder,
        string $label,
    ): RowShape {
        if ($aliases === []) {
            return $shape;
        }
        if ($shape->complete && count($aliases) !== $shape->count()) {
            $builder->addError(
                DiagnosticCode::ColumnCountMismatch,
                "{$label} declares " . count($aliases) . ' columns, but query produces ' . $shape->count() . '.',
                $span,
            );
        }
        $fields = [];
        foreach ($aliases as $i => $alias) {
            $base = $shape->fields[$i] ?? null;
            $fields[] = new Field(
                $alias,
                $base !== null ? $base->span : $span,
                $base !== null ? $base->type : TypeHint::unknown(),
                $base !== null ? $base->nullability : Nullability::Unknown,
                $base?->sourceTable,
                $base?->sourceColumn,
            );
        }

        return new RowShape($fields, true);
    }
}
