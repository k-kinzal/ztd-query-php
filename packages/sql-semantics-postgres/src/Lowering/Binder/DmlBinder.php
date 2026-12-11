<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\PostgreSql\Lowering\Binder;

use function count;

use SqlParser\Parser\Node;
use SqlSemantics\Binding\ColumnReference;
use SqlSemantics\Binding\ColumnResolutionKind;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Binding\WriteKind;
use SqlSemantics\Binding\WriteTarget;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\PostgreSql\Lowering\NameCodec;
use SqlSemantics\Platform\PostgreSql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Span;
use SqlSemantics\StatementKind;
use SqlSemantics\TypeHint;

/**
 * Binds PostgreSQL DML statements (`INSERT`, `UPDATE`, `DELETE`, `MERGE`), including `ON CONFLICT` and `RETURNING`.
 *
 * @visibility SqlSemantics\Platform\PostgreSql\Lowering
 */
final class DmlBinder
{
    /**
     * Binds a PostgreSQL `InsertStmt` CST node.
     */
    public static function bindInsert(Node $stmt, Scope $scope, StatementAnalysisBuilder $builder, string $sql): void
    {
        $builder->statementKind = StatementKind::Insert;
        $optWith = NameCodec::childNode($stmt, 'opt_with_clause') ?? NameCodec::childNode($stmt, 'with_clause');
        $workScope = $optWith !== null ? CteBinder::bindWithClause($optWith, $scope, $builder, $sql) : $scope;
        $target = NameCodec::childNode($stmt, 'insert_target');
        if ($target === null) {
            return;
        }
        $qnameNode = NameCodec::childNode($target, 'qualified_name');
        $aliasNode = NameCodec::childNode($target, 'ColId');
        $alias = $aliasNode !== null ? NameCodec::extractName($aliasNode) : null;
        [$tableRef, $visible] = FromBinder::resolveRelation(
            $qnameNode !== null ? NameCodec::qualifiedName($qnameNode) : new \SqlSemantics\QualifiedName(null, ''),
            $alias,
            NameCodec::spanOf($target),
            $workScope,
            $builder,
            true,
        );
        $targetCols = self::bindInsertRest($stmt, $visible, $workScope, $builder, $sql);
        $targetScope = $workScope->withRelation($visible);
        self::bindOnConflict($stmt, $visible, $targetScope, $builder, $sql);
        $returning = self::bindReturning($stmt, $targetScope, $builder, $sql);
        $builder->addWrite(new WriteTarget(NameCodec::spanOf($stmt), WriteKind::Insert, $tableRef, $targetCols, $returning));
        $builder->addWriteClause(DmlClauseBinder::buildInsertClause($stmt, $tableRef, $targetCols, $returning, $workScope->scopeId));
    }

    /**
     * Binds a PostgreSQL `UpdateStmt` CST node.
     */
    public static function bindUpdate(Node $stmt, Scope $scope, StatementAnalysisBuilder $builder, string $sql): void
    {
        $builder->statementKind = StatementKind::Update;
        $optWith = NameCodec::childNode($stmt, 'opt_with_clause') ?? NameCodec::childNode($stmt, 'with_clause');
        $workScope = $optWith !== null ? CteBinder::bindWithClause($optWith, $scope, $builder, $sql) : $scope;
        $relOpt = NameCodec::childNode($stmt, 'relation_expr_opt_alias');
        if ($relOpt === null) {
            return;
        }
        [$tableRef, $visible] = self::resolveOptAliasRelation($relOpt, $workScope, $builder);
        $updateScope = $workScope->withRelation($visible);
        $fromClause = NameCodec::childNode($stmt, 'from_clause');
        if ($fromClause !== null) {
            $updateScope = FromBinder::bindFromClause($fromClause, $updateScope, $builder, $sql);
        }
        $targetCols = self::bindSetClauseList(NameCodec::childNode($stmt, 'set_clause_list'), $visible, $updateScope, $builder, $sql);
        $where = NameCodec::childNode($stmt, 'where_or_current_clause') ?? NameCodec::childNode($stmt, 'where_clause');
        if ($where !== null) {
            ExprClauseBinder::bindClauseExpressions($where, $updateScope, $builder, $sql);
        }
        $returning = self::bindReturning($stmt, $updateScope, $builder, $sql);
        $builder->addWrite(new WriteTarget(NameCodec::spanOf($stmt), WriteKind::Update, $tableRef, $targetCols, $returning));
        $builder->addWriteClause(DmlClauseBinder::buildUpdateClause($stmt, $tableRef, $returning, $updateScope->scopeId));
    }

    /**
     * Binds a PostgreSQL `DeleteStmt` CST node.
     */
    public static function bindDelete(Node $stmt, Scope $scope, StatementAnalysisBuilder $builder, string $sql): void
    {
        $builder->statementKind = StatementKind::Delete;
        $optWith = NameCodec::childNode($stmt, 'opt_with_clause') ?? NameCodec::childNode($stmt, 'with_clause');
        $workScope = $optWith !== null ? CteBinder::bindWithClause($optWith, $scope, $builder, $sql) : $scope;
        $relOpt = NameCodec::childNode($stmt, 'relation_expr_opt_alias');
        if ($relOpt === null) {
            return;
        }
        [$tableRef, $visible] = self::resolveOptAliasRelation($relOpt, $workScope, $builder);
        $deleteScope = $workScope->withRelation($visible);
        $usingClause = NameCodec::childNode($stmt, 'using_clause');
        if ($usingClause !== null) {
            $deleteScope = FromBinder::bindFromClause($usingClause, $deleteScope, $builder, $sql);
        }
        $where = NameCodec::childNode($stmt, 'where_or_current_clause') ?? NameCodec::childNode($stmt, 'where_clause');
        if ($where !== null) {
            ExprClauseBinder::bindClauseExpressions($where, $deleteScope, $builder, $sql);
        }
        $returning = self::bindReturning($stmt, $deleteScope, $builder, $sql);
        $builder->addWrite(new WriteTarget(NameCodec::spanOf($stmt), WriteKind::Delete, $tableRef, [], $returning));
        $builder->addWriteClause(DmlClauseBinder::buildDeleteClause($stmt, $tableRef, $returning, $deleteScope->scopeId));
    }

    /**
     * Binds a PostgreSQL `MergeStmt` CST node.
     */
    public static function bindMerge(Node $stmt, Scope $scope, StatementAnalysisBuilder $builder, string $sql): void
    {
        $builder->statementKind = StatementKind::Merge;
        $optWith = NameCodec::childNode($stmt, 'opt_with_clause') ?? NameCodec::childNode($stmt, 'with_clause');
        $workScope = $optWith !== null ? CteBinder::bindWithClause($optWith, $scope, $builder, $sql) : $scope;
        $relOpt = NameCodec::childNode($stmt, 'relation_expr_opt_alias');
        if ($relOpt === null) {
            return;
        }
        [$tableRef, $visible] = self::resolveOptAliasRelation($relOpt, $workScope, $builder);
        $mergeScope = $workScope->withRelation($visible);
        $sourceTable = null;
        $sourceRef = NameCodec::childNode($stmt, 'table_ref');
        if ($sourceRef !== null) {
            $beforeCount = count($mergeScope->relations);
            $mergeScope = FromBinder::bindTableRef($sourceRef, $mergeScope, $builder, $sql);
            if (count($mergeScope->relations) === $beforeCount + 1) {
                $sourceTable = $mergeScope->relations[$beforeCount]->tableRef;
            }
        }
        $onExpr = NameCodec::childNode($stmt, 'a_expr');
        if ($onExpr !== null) {
            ExprBinder::bind($onExpr, $mergeScope, $builder, $sql);
        }
        $targetCols = [];
        $whenList = NameCodec::childNode($stmt, 'merge_when_list');
        if ($whenList !== null) {
            foreach ($whenList->find('opt_merge_when_condition') as $cond) {
                ExprClauseBinder::bindClauseExpressions($cond, $mergeScope, $builder, $sql);
            }
            foreach ($whenList->find('set_clause_list') as $setList) {
                foreach (self::bindSetClauseList($setList, $visible, $mergeScope, $builder, $sql) as $col) {
                    $targetCols[] = $col;
                }
            }
            foreach ($whenList->find('merge_insert') as $mi) {
                ExprClauseBinder::bindClauseExpressions($mi, $mergeScope, $builder, $sql);
            }
        }
        $returning = self::bindReturning($stmt, $mergeScope, $builder, $sql);
        $builder->addWrite(new WriteTarget(NameCodec::spanOf($stmt), WriteKind::Merge, $tableRef, $targetCols, $returning));
        $builder->addWriteClause(MergeClauseBinder::buildMergeClause($stmt, $tableRef, $sourceTable, $returning, $mergeScope->scopeId));
    }

    /**
     * Binds an `insert_rest` node (target column list and source query) and returns the target column names.
     *
     * @return list<string>
     */
    public static function bindInsertRest(Node $stmt, VisibleRelation $visible, Scope $scope, StatementAnalysisBuilder $builder, string $sql): array
    {
        $rest = NameCodec::childNode($stmt, 'insert_rest');
        if ($rest === null) {
            return [];
        }
        $targetCols = [];
        $colList = NameCodec::childNode($rest, 'insert_column_list');
        if ($colList !== null) {
            foreach ($colList->find('insert_column_item') as $item) {
                $colId = NameCodec::childNode($item, 'ColId');
                if ($colId !== null) {
                    $targetCols[] = self::bindTargetColumn(NameCodec::extractName($colId), NameCodec::spanOf($colId), $visible, $builder, $scope->scopeId);
                }
            }
        }
        $select = NameCodec::childNode($rest, 'SelectStmt');
        if ($select !== null) {
            $sourceShape = SelectBinder::bindSelect($select, $scope, $builder, $sql);
            if ($targetCols !== [] && $sourceShape->complete && $sourceShape->count() !== count($targetCols)) {
                $builder->addError(DiagnosticCode::ColumnCountMismatch, 'INSERT has more or fewer expressions than target columns', NameCodec::spanOf($rest));
            }
        }

        return $targetCols;
    }

    /**
     * Binds an `opt_on_conflict` clause, exposing the virtual `excluded` relation for `DO UPDATE`.
     */
    public static function bindOnConflict(Node $stmt, VisibleRelation $visible, Scope $targetScope, StatementAnalysisBuilder $builder, string $sql): void
    {
        $conflict = NameCodec::childNode($stmt, 'opt_on_conflict');
        if ($conflict === null) {
            return;
        }
        $excluded = new VisibleRelation('excluded', $visible->shape, $visible->tableRef, false, $visible->tableDecl);
        $conflictScope = $targetScope->withRelation($excluded);
        foreach ($conflict->find('set_clause_list') as $setList) {
            self::bindSetClauseList($setList, $visible, $conflictScope, $builder, $sql);
        }
        foreach ($conflict->find('where_clause') as $where) {
            ExprClauseBinder::bindClauseExpressions($where, $conflictScope, $builder, $sql);
        }
    }

    /**
     * Binds a `set_clause_list` node and returns the list of assigned target column names.
     *
     * @return list<string>
     */
    public static function bindSetClauseList(?Node $setList, VisibleRelation $visible, Scope $scope, StatementAnalysisBuilder $builder, string $sql): array
    {
        if ($setList === null) {
            return [];
        }
        $cols = [];
        foreach ($setList->find('set_clause') as $clause) {
            foreach ($clause->find('set_target') as $target) {
                $colId = NameCodec::childNode($target, 'ColId');
                if ($colId !== null) {
                    $cols[] = self::bindTargetColumn(NameCodec::extractName($colId), NameCodec::spanOf($colId), $visible, $builder, $scope->scopeId);
                }
            }
            $rhs = NameCodec::childNode($clause, 'a_expr') ?? NameCodec::childNode($clause, 'c_expr');
            if ($rhs !== null) {
                ExprBinder::bind($rhs, $scope, $builder, $sql);
            }
        }

        return $cols;
    }

    /**
     * Binds a single write-target column name against the target relation and returns its normalized name.
     */
    public static function bindTargetColumn(string $name, Span $span, VisibleRelation $visible, StatementAnalysisBuilder $builder, ?int $scopeId = null): string
    {
        $field = Scope::findFieldInRelation($visible, $name);
        if ($field !== null) {
            $builder->addColumn(new ColumnReference($span, null, $name, $visible->resolutionKindFor($name), $field->sourceTable, $field->sourceColumn, $field->type, $field->nullability, $scopeId));

            return $name;
        }
        $kind = $visible->shape->complete ? ColumnResolutionKind::Missing : ColumnResolutionKind::Undeclared;
        $builder->addColumn(new ColumnReference($span, null, $name, $kind, $visible->tableDecl, null, TypeHint::unknown(), Nullability::Unknown, $scopeId));
        if ($visible->shape->complete) {
            $builder->addError(DiagnosticCode::UnknownColumn, 'Column "' . $name . '" of relation "' . $visible->alias . '" does not exist', $span);
        }

        return $name;
    }

    /**
     * Resolves a `relation_expr_opt_alias` write-target node.
     *
     * @return array{TableReference, VisibleRelation}
     */
    public static function resolveOptAliasRelation(Node $relOpt, Scope $scope, StatementAnalysisBuilder $builder): array
    {
        $relExpr = NameCodec::childNode($relOpt, 'relation_expr');
        $aliasNode = NameCodec::childNode($relOpt, 'ColId');
        $alias = $aliasNode !== null ? NameCodec::extractName($aliasNode) : null;

        return FromBinder::resolveRelation(
            $relExpr !== null ? NameCodec::qualifiedName($relExpr) : new \SqlSemantics\QualifiedName(null, ''),
            $alias,
            NameCodec::spanOf($relOpt),
            $scope,
            $builder,
            true,
        );
    }

    /**
     * Binds a `returning_clause` node against the DML scope and attaches its output `RowShape` to the builder.
     */
    public static function bindReturning(Node $stmt, Scope $scope, StatementAnalysisBuilder $builder, string $sql): ?RowShape
    {
        $returning = NameCodec::childNode($stmt, 'returning_clause');
        if ($returning === null) {
            return null;
        }
        $targetList = NameCodec::childNode($returning, 'target_list');
        if ($targetList === null) {
            return null;
        }
        $shape = SelectBinder::bindTargetList($targetList, $scope, $builder, $sql);
        $builder->resultShape = $shape;

        return $shape;
    }
}
