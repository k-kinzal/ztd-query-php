<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\Sqlite\Lowering\Binder;

use SqlParser\Lexer\Token;
use SqlParser\Parser\Node;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Clause\Assignment;
use SqlSemantics\Clause\InsertSourceKind;
use SqlSemantics\Clause\UpsertAction;
use SqlSemantics\Clause\UpsertClause;
use SqlSemantics\Clause\ValueRow;
use SqlSemantics\Platform\Sqlite\Lowering\NameCodec;
use SqlSemantics\Platform\Sqlite\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Span;

/**
 * Extracts structured span-anchored DML clause metadata (VALUES rows, SET assignments, UPSERT, WHERE/RETURNING spans) for SQLite.
 *
 * @visibility SqlSemantics\Platform\Sqlite\Lowering
 */
final class DmlClauseBinder
{
    /**
     * Classifies an INSERT source (`DEFAULT VALUES`, `VALUES`, or `SELECT`) and extracts row tuples or query span.
     *
     * @return array{InsertSourceKind, list<ValueRow>, ?Span}
     */
    public static function extractInsertSource(Node $cmd, ?Node $source): array
    {
        if ($source === null) {
            return [InsertSourceKind::DefaultValues, [], null];
        }
        $noWith = NameCodec::childNode($source, 'selectnowith');
        $hasWith = NameCodec::childNode($source, 'wqlist') !== null;
        if (!$hasWith && $noWith !== null && NameCodec::childNode($noWith, 'selectnowith') === null) {
            $one = NameCodec::childNode($noWith, 'oneselect');
            if ($one !== null) {
                $values = NameCodec::childNode($one, 'values');
                if ($values !== null) {
                    return [InsertSourceKind::Values, self::extractValuesRows($values), null];
                }
                $mvalues = NameCodec::childNode($one, 'mvalues');
                if ($mvalues !== null) {
                    return [InsertSourceKind::Values, self::extractMultiValuesRows($mvalues), null];
                }
            }
        }

        return [InsertSourceKind::Query, [], NameCodec::spanOf($source)];
    }

    /**
     * Extracts the single `ValueRow` from a SQLite `values` node (`VALUES (e1, e2)`).
     *
     * @return list<ValueRow>
     */
    public static function extractValuesRows(Node $values): array
    {
        $list = NameCodec::childNode($values, 'nexprlist');
        if ($list === null) {
            return [];
        }
        $lp = self::firstToken($values, 'LP');
        $rp = self::lastToken($values, 'RP');
        $rowSpan = ($lp !== null && $rp !== null) ? NameCodec::coverSpan([$lp, $rp]) : NameCodec::spanOf($list);

        return [new ValueRow($rowSpan, self::collectExprSpans($list))];
    }

    /**
     * Extracts all `ValueRow` tuples in source order from a SQLite `mvalues` node (`VALUES (...), (...)`).
     *
     * @return list<ValueRow>
     */
    public static function extractMultiValuesRows(Node $mvalues): array
    {
        $levels = NameCodec::unroll($mvalues, static fn (Node $level): ?Node => NameCodec::childNode($level, 'mvalues'));
        $first = NameCodec::childNode($levels[0], 'values');
        $rows = $first !== null ? self::extractValuesRows($first) : [];
        foreach ($levels as $level) {
            $list = NameCodec::childNode($level, 'nexprlist');
            if ($list === null) {
                continue;
            }
            $lp = self::firstToken($level, 'LP');
            $rp = self::lastToken($level, 'RP');
            $rowSpan = ($lp !== null && $rp !== null) ? NameCodec::coverSpan([$lp, $rp]) : NameCodec::spanOf($list);
            $rows[] = new ValueRow($rowSpan, self::collectExprSpans($list));
        }

        return $rows;
    }

    /**
     * Collects the source spans of each expression inside a left-recursive `nexprlist` node.
     *
     * @return list<Span>
     */
    public static function collectExprSpans(Node $list): array
    {
        $spans = [];
        foreach (NameCodec::unroll($list, static fn (Node $level): ?Node => NameCodec::childNode($level, 'nexprlist')) as $level) {
            foreach (NameCodec::childNodes($level, 'expr') as $expr) {
                $spans[] = NameCodec::spanOf($expr);
            }
        }

        return $spans;
    }

    /**
     * Binds a left-recursive `setlist` and returns both written column names and structured `Assignment` items.
     *
     * @return array{list<string>, list<Assignment>}
     */
    public static function bindAssignments(
        Node $setList,
        VisibleRelation $targetRel,
        Scope $execScope,
        StatementAnalysisBuilder $builder,
        string $sql,
    ): array {
        $cols = [];
        $assignments = [];
        foreach (NameCodec::unroll($setList, static fn (Node $level): ?Node => NameCodec::childNode($level, 'setlist')) as $level) {
            foreach (self::bindAssignment($level, $targetRel, $execScope, $builder, $sql) as $assignment) {
                $cols[] = $assignment->column;
                $assignments[] = $assignment;
            }
        }

        return [$cols, $assignments];
    }

    /**
     * Binds the one assignment a level of a `setlist` adds: a column, or a parenthesized column list, and its value.
     *
     * @return list<Assignment>
     */
    public static function bindAssignment(
        Node $level,
        VisibleRelation $targetRel,
        Scope $execScope,
        StatementAnalysisBuilder $builder,
        string $sql,
    ): array {
        $assignments = [];
        $expr = NameCodec::childNode($level, 'expr');
        $valSpan = $expr !== null ? NameCodec::spanOf($expr) : NameCodec::spanOf($level);
        $nm = NameCodec::childNode($level, 'nm');
        $idList = NameCodec::childNode($level, 'idlist');
        $targets = $nm !== null ? [$nm] : ($idList !== null ? FromBinder::collectIdList($idList) : []);
        foreach ($targets as $colNode) {
            $colName = DmlBinder::bindTargetColumnNode($colNode, $targetRel, $builder, $execScope->id);
            $targetSpan = NameCodec::spanOf($colNode);
            $assignments[] = new Assignment($colName, null, $targetSpan, $valSpan, false, new Span($targetSpan->start, $valSpan->end));
        }
        if ($expr !== null) {
            ExprBinder::bindExpr($expr, $execScope, $builder, $sql);
        }

        return $assignments;
    }

    /**
     * Binds a SQLite `upsert` chain and returns `[?UpsertClause, ?Span $returningSpan, ?RowShape $returningShape]`.
     *
     * @return array{?UpsertClause, ?Span, ?RowShape}
     */
    public static function bindUpsertClause(
        Node $upsert,
        Scope $scope,
        VisibleRelation $targetRel,
        StatementAnalysisBuilder $builder,
        string $sql,
    ): array {
        $targetScope = $scope->hasLocalAlias($targetRel->alias) ? $scope : $scope->withRelation($targetRel);
        if (NameCodec::hasToken($upsert, 'RETURNING') && !NameCodec::hasToken($upsert, 'CONFLICT')) {
            $selCols = NameCodec::childNode($upsert, 'selcollist');

            return [
                null,
                $selCols !== null ? NameCodec::spanOf($selCols) : null,
                $selCols !== null ? SelectBinder::bindSelectList($selCols, $targetScope, $builder, $sql) : null,
            ];
        }
        if (!NameCodec::hasToken($upsert, 'CONFLICT')) {
            $ret = NameCodec::childNode($upsert, 'returning');
            if ($ret !== null) {
                $retCols = NameCodec::childNode($ret, 'selcollist');

                return [
                    null,
                    $retCols !== null ? NameCodec::spanOf($retCols) : null,
                    $retCols !== null ? SelectBinder::bindSelectList($retCols, $targetScope, $builder, $sql) : null,
                ];
            }

            return [null, null, null];
        }

        return self::bindConflictBranch($upsert, $scope, $targetScope, $targetRel, $builder, $sql);
    }

    /**
     * Binds a single `ON CONFLICT ... DO NOTHING|UPDATE` branch and follows any trailing `upsert` / `returning` node.
     *
     * @return array{?UpsertClause, ?Span, ?RowShape}
     */
    public static function bindConflictBranch(
        Node $upsert,
        Scope $scope,
        Scope $targetScope,
        VisibleRelation $targetRel,
        StatementAnalysisBuilder $builder,
        string $sql,
    ): array {
        $upsertScope = $targetScope->withRelation(new VisibleRelation('excluded', $targetRel->shape, null, false, $targetRel->tableDecl, qualifiedOnly: true));
        $sortList = NameCodec::childNode($upsert, 'sortlist');
        $conflictCols = [];
        if ($sortList !== null) {
            ExprClauseBinder::bindSortList($sortList, $targetScope, $builder, $sql);
            $conflictCols = TableConstraintBinder::extractSortListNames($sortList, $sql);
        }
        [$conflictWhere, $updateWhere] = self::partitionUpsertWheres($upsert);
        $conflictWhereSpan = self::bindOptionalWhere($conflictWhere, $targetScope, $builder, $sql);
        $setList = NameCodec::childNode($upsert, 'setlist');
        $assignments = [];
        if ($setList !== null) {
            [, $assignments] = self::bindAssignments($setList, $targetRel, $upsertScope, $builder, $sql);
        }
        $updateWhereSpan = self::bindOptionalWhere($updateWhere, $upsertScope, $builder, $sql);
        $action = NameCodec::hasToken($upsert, 'UPDATE') ? UpsertAction::DoUpdate : UpsertAction::DoNothing;
        $clause = new UpsertClause(NameCodec::spanOf($upsert), $action, $conflictCols, null, $conflictWhereSpan, $assignments, $updateWhereSpan);

        $retSpan = null;
        $retShape = null;
        $ret = NameCodec::childNode($upsert, 'returning');
        if ($ret !== null) {
            $retCols = NameCodec::childNode($ret, 'selcollist');
            if ($retCols !== null) {
                $retSpan = NameCodec::spanOf($retCols);
                $retShape = SelectBinder::bindSelectList($retCols, $targetScope, $builder, $sql);
            }
        }
        $nextUpsert = NameCodec::childNode($upsert, 'upsert');
        if ($nextUpsert !== null) {
            [, $nextRetSpan, $nextRetShape] = self::bindUpsertClause($nextUpsert, $scope, $targetRel, $builder, $sql);
            if ($nextRetSpan !== null) {
                $retSpan = $nextRetSpan;
                $retShape = $nextRetShape;
            }
        }

        return [$clause, $retSpan, $retShape];
    }

    /**
     * Separates the partial-index `ON CONFLICT (...) WHERE` node from the `DO UPDATE SET ... WHERE` node by child position relative to `setlist`.
     *
     * @return array{?Node, ?Node} `[conflictTargetWhere, doUpdateWhere]`
     */
    public static function partitionUpsertWheres(Node $upsert): array
    {
        $conflictWhere = null;
        $updateWhere = null;
        $seenSetList = false;
        foreach ($upsert->children as $child) {
            if (!$child instanceof Node) {
                continue;
            }
            if ($child->name === 'setlist') {
                $seenSetList = true;
            } elseif ($child->name === 'where_opt') {
                if ($seenSetList) {
                    $updateWhere = $child;
                } else {
                    $conflictWhere = $child;
                }
            }
        }

        return [$conflictWhere, $updateWhere];
    }

    /**
     * Binds an optional `where_opt` node and returns its predicate expression span.
     */
    public static function bindOptionalWhere(?Node $whereOpt, Scope $scope, StatementAnalysisBuilder $builder, string $sql): ?Span
    {
        if ($whereOpt === null) {
            return null;
        }
        $expr = NameCodec::childNode($whereOpt, 'expr');
        if ($expr === null) {
            return null;
        }
        ExprBinder::bindExpr($expr, $scope, $builder, $sql);

        return NameCodec::spanOf($expr);
    }

    /**
     * Extracts whether a SQLite `insert_cmd` specifies `OR IGNORE` or `OR REPLACE`.
     *
     * @return array{bool, bool} `[isReplace, ignore]`
     */
    public static function classifyInsertCmd(?Node $insertCmd): array
    {
        if ($insertCmd === null) {
            return [false, false];
        }
        $isReplace = NameCodec::hasToken($insertCmd, 'REPLACE');
        $ignore = false;
        $orconf = NameCodec::childNode($insertCmd, 'orconf');
        if ($orconf !== null) {
            $resolve = NameCodec::childNode($orconf, 'resolvetype');
            if ($resolve !== null) {
                if (NameCodec::hasToken($resolve, 'REPLACE')) {
                    $isReplace = true;
                }
                if (NameCodec::hasToken($resolve, 'IGNORE')) {
                    $ignore = true;
                }
            }
        }

        return [$isReplace, $ignore];
    }

    /**
     * Returns the first direct child token matching `$tokenName`, or null.
     */
    public static function firstToken(Node $node, string $tokenName): ?Token
    {
        foreach ($node->children as $child) {
            if ($child instanceof Token && $child->name === $tokenName) {
                return $child;
            }
        }

        return null;
    }

    /**
     * Returns the last direct child token matching `$tokenName`, or null.
     */
    public static function lastToken(Node $node, string $tokenName): ?Token
    {
        $found = null;
        foreach ($node->children as $child) {
            if ($child instanceof Token && $child->name === $tokenName) {
                $found = $child;
            }
        }

        return $found;
    }
}
