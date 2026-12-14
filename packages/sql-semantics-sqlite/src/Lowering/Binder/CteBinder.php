<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\Sqlite\Lowering\Binder;

use function array_filter;
use function array_slice;
use function array_values;
use function count;

use SqlParser\Parser\Node;
use SqlSemantics\Binding\CteDefinition;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\QueryScopeKind;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Binding\WithClause;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\Sqlite\Contract\AnalysisException;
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
        $added = self::ownCtes(array_slice($builder->ctes, $before), $scope->id);
        if ($added !== []) {
            $builder->addWithClause(new WithClause(NameCodec::spanOf($withNode), $recursive, $added, $scope->id));
        }

        return $nextScope;
    }

    /**
     * Keeps the CTEs a `WITH` clause defines, leaving out those of `WITH` clauses nested in their bodies.
     *
     * Binding the bodies of `WITH c AS (SELECT * FROM (WITH d AS (SELECT 1) SELECT * FROM d))` records `d`
     * before `c`; only `c` belongs to the outer clause, whose CTEs carry the scope the clause opens in.
     *
     * @param list<CteDefinition> $ctes CTEs recorded while the clause was bound
     * @return list<CteDefinition>
     */
    public static function ownCtes(array $ctes, ?int $scopeId): array
    {
        return array_values(array_filter($ctes, static fn (CteDefinition $cte): bool => $cte->scopeId === $scopeId));
    }

    /**
     * Binds a left-recursive `wqlist` of CTE items (supporting SQLite forward CTE references).
     */
    public static function bindWqList(Node $wqList, bool $recursive, Scope $scope, StatementAnalysisBuilder $builder, string $sql): Scope
    {
        $items = self::collectWqItems($wqList);
        $seedScope = $scope;
        if (count($items) > 1) {
            $seedScope = self::preseedForwardCtes($items, $recursive, $scope, $sql);
        }
        $seen = [];
        $currentScope = $scope;
        foreach ($items as $item) {
            $name = self::cteName($item);
            $key = NameCodec::normalize($name);
            $isDup = isset($seen[$key]);
            $seen[$key] = true;
            $bindScope = $currentScope;
            foreach ($seedScope->ctes as $cteKey => $cteDef) {
                if (!isset($bindScope->ctes[$cteKey])) {
                    $bindScope = $bindScope->withCte($cteDef);
                }
            }
            $currentScope = self::bindWqItem($item, $recursive, $bindScope, $builder, $sql, $isDup);
            $latestCte = $currentScope->findCte($name);
            if ($latestCte !== null) {
                $seedScope = $seedScope->withCte($latestCte);
            }
        }

        return $currentScope;
    }

    /**
     * Flattens a left-recursive `wqlist` into an ordered list of `wqitem` nodes.
     *
     * @return list<Node>
     */
    public static function collectWqItems(Node $wqList): array
    {
        $items = [];
        foreach (NameCodec::unroll($wqList, static fn (Node $level): ?Node => NameCodec::childNode($level, 'wqlist')) as $level) {
            $item = NameCodec::childNode($level, 'wqitem');
            if ($item !== null) {
                $items[] = $item;
            }
        }

        return $items;
    }

    /**
     * Pre-resolves CTE shapes in reverse order on a scratch builder so forward CTE references resolve cleanly.
     *
     * @param list<Node> $items
     */
    public static function preseedForwardCtes(array $items, bool $recursive, Scope $scope, string $sql): Scope
    {
        $seeded = $scope;
        foreach ($items as $item) {
            $withNm = NameCodec::childNode($item, 'withnm');
            $name = self::cteName($item);
            $nameSpan = $withNm !== null ? NameCodec::spanOf($withNm) : NameCodec::spanOf($item);
            $colAliases = self::extractEidListNames(NameCodec::childNode($item, 'eidlist_opt'));
            $subSelect = NameCodec::childNode($item, 'select');
            $bodySpan = $subSelect !== null ? NameCodec::spanOf($subSelect) : $nameSpan;
            $fields = [];
            foreach ($colAliases as $alias) {
                $fields[] = new Field($alias, $nameSpan, TypeHint::unknown(), Nullability::Unknown);
            }
            $seeded = $seeded->withCte(new CteDefinition(NameCodec::spanOf($item), $bodySpan, $name, $recursive, $colAliases, new RowShape($fields, $colAliases !== []), StatementKind::Select, $scope->id));
        }
        $scratch = new StatementAnalysisBuilder();
        for ($i = count($items) - 1; $i >= 0; --$i) {
            $seeded = self::bindWqItem($items[$i], $recursive, $seeded, $scratch, $sql, false);
        }

        return $seeded;
    }

    /**
     * Extracts the name a `wqitem` gives its common table expression.
     *
     * SQLite accepts a zero-length CTE name (`WITH '' AS (SELECT 1) SELECT 2`), but the model names every CTE and its
     * query scope, so such a statement is refused as NameCodec::requiredName() refuses other zero-length names.
     *
     * @throws AnalysisException When the CTE name is zero-length
     */
    public static function cteName(Node $item): string
    {
        return NameCodec::requiredName(NameCodec::childNode($item, 'withnm') ?? $item);
    }

    /**
     * Binds a single `wqitem` CTE definition.
     */
    public static function bindWqItem(Node $item, bool $recursive, Scope $scope, StatementAnalysisBuilder $builder, string $sql, bool $duplicate = false): Scope
    {
        $withNm = NameCodec::childNode($item, 'withnm');
        $name = self::cteName($item);
        $nameSpan = $withNm !== null ? NameCodec::spanOf($withNm) : NameCodec::spanOf($item);
        $colAliases = self::extractEidListNames(NameCodec::childNode($item, 'eidlist_opt'));
        $subSelect = NameCodec::childNode($item, 'select');
        $bodySpan = $subSelect !== null ? NameCodec::spanOf($subSelect) : $nameSpan;

        if ($duplicate) {
            $builder->addUnconditionalError(DiagnosticCode::DuplicateAlias, "Duplicate CTE name '{$name}'.", $nameSpan);
        }
        $bodyScopeId = $builder->openScope($scope->id, QueryScopeKind::CommonTable, $bodySpan, $name);
        $bodyScope = $scope->child($bodyScopeId);
        if ($recursive) {
            $seedFields = [];
            foreach ($colAliases as $alias) {
                $seedFields[] = new Field($alias, $nameSpan, TypeHint::unknown(), Nullability::Unknown);
            }
            $seedShape = new RowShape($seedFields, $colAliases !== []);
            $bodyScope = $bodyScope->withCte(new CteDefinition(NameCodec::spanOf($item), $bodySpan, $name, true, $colAliases, $seedShape, StatementKind::Select, $scope->id));
        }
        $shape = $subSelect !== null ? SelectBinder::bindSelect($subSelect, $bodyScope, $builder, $sql) : new RowShape([], false);
        $shape = self::applyColumnAliases($shape, $colAliases, $nameSpan, $builder, "CTE '{$name}'");
        $cte = new CteDefinition(NameCodec::spanOf($item), $bodySpan, $name, $recursive, $colAliases, $shape, StatementKind::Select, $scope->id);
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
