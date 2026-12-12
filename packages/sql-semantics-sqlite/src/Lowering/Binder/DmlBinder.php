<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\Sqlite\Lowering\Binder;

use function count;

use SqlParser\Parser\Node;
use SqlSemantics\Binding\ColumnReference;
use SqlSemantics\Binding\ColumnResolutionKind;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Binding\WriteKind;
use SqlSemantics\Binding\WriteTarget;
use SqlSemantics\Clause\DeleteClause;
use SqlSemantics\Clause\InsertClause;
use SqlSemantics\Clause\UpdateClause;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\Sqlite\Lowering\NameCodec;
use SqlSemantics\Platform\Sqlite\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Span;
use SqlSemantics\StatementKind;
use SqlSemantics\TypeHint;

/**
 * Binds SQLite INSERT, REPLACE, UPDATE, DELETE, UPSERT, and RETURNING clauses.
 *
 * @visibility SqlSemantics\Platform\Sqlite\Lowering
 */
final class DmlBinder
{
    /**
     * Binds an `INSERT` or `REPLACE` command.
     */
    public static function bindInsert(Node $cmd, Scope $scope, StatementAnalysisBuilder $builder, string $sql): void
    {
        [$isReplace, $isIgnore] = DmlClauseBinder::classifyInsertCmd(NameCodec::childNode($cmd, 'insert_cmd'));
        $builder->statementKind = $isReplace ? StatementKind::Replace : StatementKind::Insert;
        $with = NameCodec::childNode($cmd, 'with');
        if ($with !== null) {
            $scope = CteBinder::bindWithClause($with, $scope, $builder, $sql);
        }
        $xfull = NameCodec::childNode($cmd, 'xfullname');
        if ($xfull === null) {
            return;
        }
        [$targetRel, $targetRef] = self::bindWriteRelation($xfull, $scope, $builder);
        $targetCols = self::bindTargetColumns(NameCodec::childNode($cmd, 'idlist_opt'), $targetRel, $builder, $scope->id);
        $source = NameCodec::childNode($cmd, 'select');
        if ($source !== null) {
            $sourceShape = SelectBinder::bindSelect($source, $scope, $builder, $sql);
            self::checkInsertArity($targetCols, $targetRel, $sourceShape, NameCodec::spanOf($source), $builder);
        }
        [$sourceKind, $valueRows, $querySpan] = DmlClauseBinder::extractInsertSource($cmd, $source);
        $returningShape = null;
        $returningSpan = null;
        $upsertClause = null;
        $upsert = NameCodec::childNode($cmd, 'upsert');
        if ($upsert !== null) {
            [$upsertClause, $returningSpan, $returningShape] = DmlClauseBinder::bindUpsertClause($upsert, $scope, $targetRel, $builder, $sql);
        }
        $returning = NameCodec::childNode($cmd, 'returning');
        if ($returning !== null) {
            $selCols = NameCodec::childNode($returning, 'selcollist');
            if ($selCols !== null) {
                $returningShape = SelectBinder::bindSelectList($selCols, $scope->withRelation($targetRel), $builder, $sql);
                $returningSpan = NameCodec::spanOf($selCols);
            }
        }
        if ($returningShape !== null) {
            $builder->resultShape = $returningShape;
        }
        $cmdSpan = NameCodec::spanOf($cmd);
        $builder->addWrite(new WriteTarget($cmdSpan, $isReplace ? WriteKind::Replace : WriteKind::Insert, $targetRef, $targetCols, $returningShape));
        $builder->addWriteClause(new InsertClause($cmdSpan, $isReplace, $isIgnore, $targetRef, $targetCols, $sourceKind, $valueRows, $querySpan, [], $upsertClause, $returningSpan, $returningShape, $scope->id));
    }

    /**
     * Binds an `UPDATE` command including optional `WITH`, `FROM`, `SET`, `WHERE`, and `RETURNING`.
     */
    public static function bindUpdate(Node $cmd, Scope $scope, StatementAnalysisBuilder $builder, string $sql): void
    {
        $builder->statementKind = StatementKind::Update;
        $with = NameCodec::childNode($cmd, 'with');
        if ($with !== null) {
            $scope = CteBinder::bindWithClause($with, $scope, $builder, $sql);
        }
        $xfull = NameCodec::childNode($cmd, 'xfullname');
        if ($xfull === null) {
            return;
        }
        [$targetRel, $targetRef] = self::bindWriteRelation($xfull, $scope, $builder);
        $execScope = $scope->withRelation($targetRel);
        $from = NameCodec::childNode($cmd, 'from');
        $fromSpan = null;
        if ($from !== null) {
            $execScope = FromBinder::bindFrom($from, $execScope, $builder, $sql);
            $tabList = NameCodec::childNode($from, 'seltablist');
            $fromSpan = $tabList !== null ? NameCodec::spanOf($tabList) : null;
        }
        $setList = NameCodec::childNode($cmd, 'setlist');
        [$writtenCols, $assignments] = $setList !== null ? DmlClauseBinder::bindAssignments($setList, $targetRel, $execScope, $builder, $sql) : [[], []];
        $whereOptRet = NameCodec::childNode($cmd, 'where_opt_ret');
        $returningShape = self::bindWhereOptRet($whereOptRet, $execScope, $builder, $sql, $scope->withRelation($targetRel));
        $whereSpan = $whereOptRet !== null && NameCodec::childNode($whereOptRet, 'expr') !== null
            ? NameCodec::spanOf(NameCodec::childNode($whereOptRet, 'expr'))
            : null;
        $returningSpan = $whereOptRet !== null && NameCodec::childNode($whereOptRet, 'selcollist') !== null
            ? NameCodec::spanOf(NameCodec::childNode($whereOptRet, 'selcollist'))
            : null;
        if ($returningShape !== null) {
            $builder->resultShape = $returningShape;
        }
        $cmdSpan = NameCodec::spanOf($cmd);
        $builder->addWrite(new WriteTarget($cmdSpan, WriteKind::Update, $targetRef, $writtenCols, $returningShape));
        $builder->addWriteClause(new UpdateClause($cmdSpan, [$targetRef], $assignments, $fromSpan, $whereSpan, null, null, $returningSpan, $returningShape, $scope->id));
    }

    /**
     * Binds a `DELETE` command including optional `WITH`, `WHERE`, and `RETURNING`.
     */
    public static function bindDelete(Node $cmd, Scope $scope, StatementAnalysisBuilder $builder, string $sql): void
    {
        $builder->statementKind = StatementKind::Delete;
        $with = NameCodec::childNode($cmd, 'with');
        if ($with !== null) {
            $scope = CteBinder::bindWithClause($with, $scope, $builder, $sql);
        }
        $xfull = NameCodec::childNode($cmd, 'xfullname');
        if ($xfull === null) {
            return;
        }
        [$targetRel, $targetRef] = self::bindWriteRelation($xfull, $scope, $builder);
        $execScope = $scope->withRelation($targetRel);
        $whereOptRet = NameCodec::childNode($cmd, 'where_opt_ret');
        $returningShape = self::bindWhereOptRet($whereOptRet, $execScope, $builder, $sql);
        $whereSpan = $whereOptRet !== null && NameCodec::childNode($whereOptRet, 'expr') !== null
            ? NameCodec::spanOf(NameCodec::childNode($whereOptRet, 'expr'))
            : null;
        $returningSpan = $whereOptRet !== null && NameCodec::childNode($whereOptRet, 'selcollist') !== null
            ? NameCodec::spanOf(NameCodec::childNode($whereOptRet, 'selcollist'))
            : null;
        if ($returningShape !== null) {
            $builder->resultShape = $returningShape;
        }
        $cmdSpan = NameCodec::spanOf($cmd);
        $builder->addWrite(new WriteTarget($cmdSpan, WriteKind::Delete, $targetRef, [], $returningShape));
        $builder->addWriteClause(new DeleteClause($cmdSpan, [$targetRef], null, $whereSpan, null, null, $returningSpan, $returningShape, $scope->id));
    }

    /**
     * Resolves a write target `xfullname` against the catalog and returns `[VisibleRelation, TableReference]`.
     *
     * @return array{VisibleRelation, TableReference}
     */
    public static function bindWriteRelation(Node $xfull, Scope $scope, StatementAnalysisBuilder $builder): array
    {
        [$qname, $alias] = NameCodec::fromXfullname($xfull);
        $span = NameCodec::spanOf($xfull);
        $rel = FromBinder::resolveRelation($qname, $alias, $span, $scope, $builder, false, true);
        $ref = $rel->tableRef ?? $builder->tables[count($builder->tables) - 1];

        return [$rel, $ref];
    }

    /**
     * Validates an optional INSERT target column list `(col1, col2)` against the target relation.
     *
     * @return list<string>
     */
    public static function bindTargetColumns(?Node $idListOpt, VisibleRelation $targetRel, StatementAnalysisBuilder $builder, ?int $scopeId = null): array
    {
        if ($idListOpt === null) {
            return [];
        }
        $idList = NameCodec::childNode($idListOpt, 'idlist');
        if ($idList === null) {
            return [];
        }
        $cols = [];
        foreach (FromBinder::collectIdList($idList) as $nm) {
            $cols[] = self::bindTargetColumnNode($nm, $targetRel, $builder, $scopeId);
        }

        return $cols;
    }

    /**
     * Binds and validates one target column `nm` node on a write target relation.
     */
    public static function bindTargetColumnNode(Node $nm, VisibleRelation $targetRel, StatementAnalysisBuilder $builder, ?int $scopeId = null): string
    {
        $name = NameCodec::extractName($nm);
        $span = NameCodec::spanOf($nm);
        $field = Scope::findFieldInRelation($targetRel, $name);
        if ($field !== null) {
            $builder->addColumn(new ColumnReference($span, null, $name, $targetRel->resolutionKindFor($name), $field->sourceTable, $field->sourceColumn, $field->type, $field->nullability, $scopeId));
            if ($field->sourceColumn !== null && $field->sourceColumn->generated) {
                $builder->addError(DiagnosticCode::GeneratedColumnWrite, "Cannot modify generated column '{$name}' on '{$targetRel->alias}'.", $span);
            }

            return $name;
        }
        if (!$targetRel->shape->complete) {
            $builder->addColumn(new ColumnReference($span, null, $name, ColumnResolutionKind::Undeclared, $targetRel->tableDecl, null, TypeHint::unknown(), Nullability::Unknown, $scopeId));

            return $name;
        }
        $builder->addColumn(new ColumnReference($span, null, $name, ColumnResolutionKind::Missing, $targetRel->tableDecl, null, TypeHint::unknown(), Nullability::Unknown, $scopeId));
        $builder->addError(DiagnosticCode::UnknownColumn, "Target column '{$name}' does not exist on '{$targetRel->alias}'.", $span);

        return $name;
    }

    /**
     * Checks that an INSERT source row width matches the explicit target columns or non-generated table columns.
     *
     * @param list<string> $targetCols
     */
    public static function checkInsertArity(
        array $targetCols,
        VisibleRelation $targetRel,
        RowShape $sourceShape,
        Span $span,
        StatementAnalysisBuilder $builder,
    ): void {
        if (!$sourceShape->complete) {
            return;
        }
        if ($targetCols !== []) {
            if (count($targetCols) !== $sourceShape->count()) {
                $builder->addError(
                    DiagnosticCode::ColumnCountMismatch,
                    'INSERT specifies ' . count($targetCols) . ' target columns, but source produces ' . $sourceShape->count() . '.',
                    $span,
                );
            }

            return;
        }
        if ($targetRel->tableDecl !== null && $targetRel->tableDecl->complete) {
            $writableCount = 0;
            foreach ($targetRel->tableDecl->columns as $col) {
                if (!$col->generated) {
                    $writableCount++;
                }
            }
            if ($writableCount !== $sourceShape->count()) {
                $builder->addError(
                    DiagnosticCode::ColumnCountMismatch,
                    "INSERT into '{$targetRel->alias}' expects {$writableCount} values, got " . $sourceShape->count() . '.',
                    $span,
                );
            }
        }
    }

    /**
     * Binds a left-recursive `setlist` (`col = expr`, `(c1, c2) = expr`) and returns written column names.
     *
     * @return list<string>
     */
    public static function bindSetList(Node $setList, VisibleRelation $targetRel, Scope $execScope, StatementAnalysisBuilder $builder, string $sql): array
    {
        $cols = [];
        foreach (NameCodec::unroll($setList, static fn (Node $level): ?Node => NameCodec::childNode($level, 'setlist')) as $level) {
            $nm = NameCodec::childNode($level, 'nm');
            if ($nm !== null) {
                $cols[] = self::bindTargetColumnNode($nm, $targetRel, $builder, $execScope->id);
            }
            $idList = NameCodec::childNode($level, 'idlist');
            if ($idList !== null) {
                foreach (FromBinder::collectIdList($idList) as $colNode) {
                    $cols[] = self::bindTargetColumnNode($colNode, $targetRel, $builder, $execScope->id);
                }
            }
            $expr = NameCodec::childNode($level, 'expr');
            if ($expr !== null) {
                ExprBinder::bindExpr($expr, $execScope, $builder, $sql);
            }
        }

        return $cols;
    }

    /**
     * Binds an `upsert` clause (`ON CONFLICT ... DO UPDATE SET ... RETURNING ...`) and returns any RETURNING shape.
     */
    public static function bindUpsert(Node $upsert, Scope $scope, VisibleRelation $targetRel, StatementAnalysisBuilder $builder, string $sql): ?RowShape
    {
        $targetScope = $scope->hasLocalAlias($targetRel->alias) ? $scope : $scope->withRelation($targetRel);
        $upsertScope = $targetScope->withRelation(new VisibleRelation('excluded', $targetRel->shape, null, false, $targetRel->tableDecl, qualifiedOnly: true));
        $sortList = NameCodec::childNode($upsert, 'sortlist');
        if ($sortList !== null) {
            ExprClauseBinder::bindSortList($sortList, $targetScope, $builder, $sql);
        }
        [$conflictWhere, $updateWhere] = DmlClauseBinder::partitionUpsertWheres($upsert);
        if ($conflictWhere !== null) {
            $w0 = NameCodec::childNode($conflictWhere, 'expr');
            if ($w0 !== null) {
                ExprBinder::bindExpr($w0, $targetScope, $builder, $sql);
            }
        }
        $setList = NameCodec::childNode($upsert, 'setlist');
        if ($setList !== null) {
            self::bindSetList($setList, $targetRel, $upsertScope, $builder, $sql);
        }
        if ($updateWhere !== null) {
            $w1 = NameCodec::childNode($updateWhere, 'expr');
            if ($w1 !== null) {
                ExprBinder::bindExpr($w1, $upsertScope, $builder, $sql);
            }
        }
        $selCols = NameCodec::childNode($upsert, 'selcollist');
        if ($selCols !== null) {
            return SelectBinder::bindSelectList($selCols, $targetScope, $builder, $sql);
        }
        $ret = NameCodec::childNode($upsert, 'returning');
        if ($ret !== null) {
            $retCols = NameCodec::childNode($ret, 'selcollist');
            if ($retCols !== null) {
                return SelectBinder::bindSelectList($retCols, $targetScope, $builder, $sql);
            }
        }
        $nextUpsert = NameCodec::childNode($upsert, 'upsert');
        if ($nextUpsert !== null) {
            return self::bindUpsert($nextUpsert, $scope, $targetRel, $builder, $sql);
        }

        return null;
    }

    /**
     * Binds a `where_opt_ret` clause (optional `WHERE expr` and optional `RETURNING selcollist`).
     *
     * RETURNING reads the written table only, so it is bound in the returning scope when one is given: the tables
     * of an `UPDATE ... FROM` are visible to its WHERE clause and not to its RETURNING clause.
     */
    public static function bindWhereOptRet(?Node $node, Scope $scope, StatementAnalysisBuilder $builder, string $sql, ?Scope $returningScope = null): ?RowShape
    {
        if ($node === null) {
            return null;
        }
        $expr = NameCodec::childNode($node, 'expr');
        if ($expr !== null) {
            ExprBinder::bindExpr($expr, $scope, $builder, $sql);
        }
        $selCols = NameCodec::childNode($node, 'selcollist');
        if ($selCols !== null) {
            return SelectBinder::bindSelectList($selCols, $returningScope ?? $scope, $builder, $sql);
        }

        return null;
    }
}
