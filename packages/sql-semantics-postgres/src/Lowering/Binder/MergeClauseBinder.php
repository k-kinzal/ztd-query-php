<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\PostgreSql\Lowering\Binder;

use SqlParser\Parser\Node;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Clause\MergeActionKind;
use SqlSemantics\Clause\MergeClause;
use SqlSemantics\Clause\MergeWhenClause;
use SqlSemantics\Platform\PostgreSql\Lowering\NameCodec;
use SqlSemantics\Span;

/**
 * Extracts span-anchored `MergeClause` and `MergeWhenClause` structures from PostgreSQL `MergeStmt` CST nodes.
 *
 * @visibility SqlSemantics\Platform\PostgreSql\Lowering
 */
final class MergeClauseBinder
{
    /**
     * Builds a `MergeClause` for a PostgreSQL `MergeStmt` node.
     */
    public static function buildMergeClause(
        Node $stmt,
        TableReference $target,
        ?TableReference $sourceTable,
        ?RowShape $returningShape,
        ?int $scopeId,
    ): MergeClause {
        $sourceRef = NameCodec::childNode($stmt, 'table_ref');
        $sourceSpan = $sourceRef !== null ? NameCodec::spanOf($sourceRef) : new Span(0, 0);
        $onExpr = NameCodec::childNode($stmt, 'a_expr');
        $onSpan = $onExpr !== null ? NameCodec::spanOf($onExpr) : new Span(0, 0);
        $whenClauses = self::collectMergeWhenClauses(NameCodec::childNode($stmt, 'merge_when_list'));
        $returningSpan = DmlClauseBinder::extractReturningSpan($stmt);

        return new MergeClause(
            NameCodec::spanOf($stmt),
            $target,
            $sourceSpan,
            $sourceTable,
            $onSpan,
            $whenClauses,
            $returningSpan,
            $returningShape,
            $scopeId,
        );
    }

    /**
     * Flattens a `merge_when_list` into ordered `MergeWhenClause` objects.
     *
     * @return list<MergeWhenClause>
     */
    public static function collectMergeWhenClauses(?Node $whenList): array
    {
        if ($whenList === null) {
            return [];
        }
        $clauses = [];
        foreach ($whenList->children as $child) {
            if (!$child instanceof Node) {
                continue;
            }
            if ($child->name === 'merge_when_list') {
                foreach (self::collectMergeWhenClauses($child) as $nested) {
                    $clauses[] = $nested;
                }
            } elseif ($child->name === 'merge_when_clause') {
                $clauses[] = self::bindMergeWhenClause($child);
            }
        }

        return $clauses;
    }

    /**
     * Binds a single PostgreSQL `merge_when_clause` node into a `MergeWhenClause`.
     *
     * PostgreSQL 17 spells `WHEN [NOT] MATCHED [BY ...]` in its own node; PostgreSQL 16 writes
     * `WHEN [NOT] MATCHED` as tokens of the clause itself, so `NOT` is looked for wherever the release puts it.
     */
    public static function bindMergeWhenClause(Node $whenNode): MergeWhenClause
    {
        $matchKind = NameCodec::childNode($whenNode, 'merge_when_tgt_matched')
            ?? NameCodec::childNode($whenNode, 'merge_when_tgt_not_matched')
            ?? $whenNode;
        $matched = !NameCodec::hasToken($matchKind, 'NOT');
        $optCond = NameCodec::childNode($whenNode, 'opt_merge_when_condition');
        $condExpr = $optCond !== null ? NameCodec::childNode($optCond, 'a_expr') : null;
        $condSpan = $condExpr !== null ? NameCodec::spanOf($condExpr) : null;
        $update = NameCodec::childNode($whenNode, 'merge_update');
        if ($update !== null) {
            return new MergeWhenClause(
                NameCodec::spanOf($whenNode),
                $matched,
                $condSpan,
                MergeActionKind::Update,
                [],
                [],
                DmlClauseBinder::collectAssignments(NameCodec::childNode($update, 'set_clause_list')),
            );
        }
        if (NameCodec::childNode($whenNode, 'merge_delete') !== null) {
            return new MergeWhenClause(NameCodec::spanOf($whenNode), $matched, $condSpan, MergeActionKind::Delete);
        }
        $insert = NameCodec::childNode($whenNode, 'merge_insert');
        if ($insert !== null) {
            $cols = [];
            $colList = NameCodec::childNode($insert, 'insert_column_list');
            if ($colList !== null) {
                foreach ($colList->find('insert_column_item') as $item) {
                    $colId = NameCodec::childNode($item, 'ColId');
                    if ($colId !== null) {
                        $cols[] = NameCodec::extractName($colId);
                    }
                }
            }
            $valSpans = [];
            $valClause = NameCodec::childNode($insert, 'merge_values_clause');
            $exprList = $valClause !== null ? NameCodec::childNode($valClause, 'expr_list') : null;
            if ($exprList !== null) {
                foreach (SelectBinder::collectExprList($exprList) as $expr) {
                    $valSpans[] = NameCodec::spanOf($expr);
                }
            }

            return new MergeWhenClause(NameCodec::spanOf($whenNode), $matched, $condSpan, MergeActionKind::Insert, $cols, $valSpans);
        }

        return new MergeWhenClause(NameCodec::spanOf($whenNode), $matched, $condSpan, MergeActionKind::DoNothing);
    }
}
