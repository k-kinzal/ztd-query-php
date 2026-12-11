<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\PostgreSql\Lowering\Binder;

use function array_map;
use function array_merge;

use SqlParser\Parser\Node;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Platform\PostgreSql\Lowering\NameCodec;
use SqlSemantics\Platform\PostgreSql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Schema\Catalog;

/**
 * Resolves PostgreSQL `NATURAL JOIN` and `JOIN ... USING (...)` column coalescing and output ordering.
 *
 * @visibility SqlSemantics\Platform\PostgreSql\Lowering
 */
final class JoinCoalescer
{
    /**
     * Extracts column names coalesced by `NATURAL JOIN` or `JOIN ... USING (...)` and validates `USING` names against both sides.
     *
     * @param list<VisibleRelation> $leftRels
     * @param list<VisibleRelation> $rightRels
     * @return list<string>
     */
    public static function extractCoalescedColumns(
        Node $joined,
        ?Node $qual,
        array $leftRels,
        array $rightRels,
        Catalog $catalog,
        StatementAnalysisBuilder $builder,
    ): array {
        if (NameCodec::hasToken($joined, 'NATURAL')) {
            return self::sharedColumns($leftRels, $rightRels);
        }
        if ($qual === null) {
            return [];
        }
        $nameList = NameCodec::childNode($qual, 'name_list');
        if ($nameList === null) {
            return [];
        }
        $cols = [];
        $leftScope = new Scope($catalog, [], $leftRels);
        $rightScope = new Scope($catalog, [], $rightRels);
        foreach ($nameList->find('name') as $nameNode) {
            $col = NameCodec::extractName($nameNode);
            $lRes = $leftScope->resolveUnqualifiedColumn($col);
            $rRes = $rightScope->resolveUnqualifiedColumn($col);
            if ($lRes['status'] === 'missing' || $rRes['status'] === 'missing') {
                $builder->addError(DiagnosticCode::UnknownColumn, 'USING column "' . $col . '" does not exist', NameCodec::spanOf($nameNode));
            }
            $cols[] = $col;
        }

        return $cols;
    }

    /**
     * Collects column names shared by visible left and right join sides, in left-side column order.
     *
     * @param list<VisibleRelation> $leftRels
     * @param list<VisibleRelation> $rightRels
     * @return list<string>
     */
    public static function sharedColumns(array $leftRels, array $rightRels): array
    {
        $rightNames = [];
        foreach ($rightRels as $rel) {
            foreach ($rel->shape->fields as $f) {
                if ($f->name !== null && !$rel->isHiddenColumn($f->name)) {
                    $rightNames[$f->name] = true;
                }
            }
        }
        $shared = [];
        $seen = [];
        foreach ($leftRels as $rel) {
            foreach ($rel->shape->fields as $f) {
                if ($f->name !== null && !$rel->isHiddenColumn($f->name) && isset($rightNames[$f->name]) && !isset($seen[$f->name])) {
                    $shared[] = $f->name;
                    $seen[$f->name] = true;
                }
            }
        }

        return $shared;
    }

    /**
     * Combines pre-existing, left, and right relations, prepending coalesced `USING`/`NATURAL` columns in PostgreSQL order.
     *
     * @param list<VisibleRelation> $prefixRels
     * @param list<VisibleRelation> $leftRels
     * @param list<VisibleRelation> $rightRels
     * @param list<string> $coalescedCols
     * @return list<VisibleRelation>
     */
    public static function assembleJoinedRelations(
        array $prefixRels,
        array $leftRels,
        array $rightRels,
        array $coalescedCols,
        bool $isRight,
        bool $isFull,
        ?Node $qual,
    ): array {
        if ($coalescedCols === []) {
            return array_merge($prefixRels, $leftRels, $rightRels);
        }
        $primary = $isRight ? $rightRels : $leftRels;
        $fallback = $isRight ? $leftRels : $rightRels;
        $coalescedFields = [];
        foreach ($coalescedCols as $col) {
            $field = self::findVisibleField($primary, $col) ?? self::findVisibleField($fallback, $col);
            if ($field !== null) {
                $coalescedFields[] = $isFull ? Scope::widenNullability($field) : $field;
            }
        }
        $joinAlias = '';
        $usingAlias = $qual !== null ? NameCodec::childNode($qual, 'opt_alias_clause_for_join_using') : null;
        if ($usingAlias !== null) {
            $colId = NameCodec::childNode($usingAlias, 'ColId');
            if ($colId !== null) {
                $joinAlias = NameCodec::extractName($colId);
            }
        }
        $coalescedRel = new VisibleRelation($joinAlias, new RowShape($coalescedFields, true), null, $isFull, null);
        $hiddenLeft = array_map(static fn (VisibleRelation $rel): VisibleRelation => $rel->withHiddenColumns($coalescedCols), $leftRels);
        $hiddenRight = array_map(static fn (VisibleRelation $rel): VisibleRelation => $rel->withHiddenColumns($coalescedCols), $rightRels);

        return array_merge($prefixRels, [$coalescedRel], $hiddenLeft, $hiddenRight);
    }

    /**
     * Finds the first non-hidden field matching `$columnName` across a list of visible relations.
     *
     * @param list<VisibleRelation> $rels
     */
    public static function findVisibleField(array $rels, string $columnName): ?Field
    {
        foreach ($rels as $rel) {
            if ($rel->isHiddenColumn($columnName)) {
                continue;
            }
            $field = Scope::findFieldInRelation($rel, $columnName);
            if ($field !== null) {
                return $field;
            }
        }

        return null;
    }
}
