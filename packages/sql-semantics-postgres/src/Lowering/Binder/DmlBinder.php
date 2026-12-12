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
            foreach (self::outermostSetLists($whenList) as $setList) {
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
        $targetSpans = [];
        $colList = NameCodec::childNode($rest, 'insert_column_list');
        if ($colList !== null) {
            foreach ($colList->find('insert_column_item') as $item) {
                $colId = NameCodec::childNode($item, 'ColId');
                if ($colId !== null) {
                    $colSpan = NameCodec::spanOf($colId);
                    $targetCols[] = self::bindTargetColumn(NameCodec::extractName($colId), $colSpan, $visible, $builder, $scope->scopeId, true);
                    $targetSpans[] = $colSpan;
                }
            }
            $duplicate = NameCodec::firstDuplicate(self::wholeColumnTargets($colList, 'insert_column_item'));
            if ($duplicate !== null) {
                $builder->addError(DiagnosticCode::DuplicateColumn, 'Column "' . $duplicate . '" specified more than once', NameCodec::spanOf($colList));
            }
        }
        $select = NameCodec::childNode($rest, 'SelectStmt');
        if ($select !== null) {
            $sourceShape = SelectBinder::bindSelect($select, $scope, $builder, $sql);
            if ($targetCols !== [] && $sourceShape->complete && $sourceShape->count() !== count($targetCols)) {
                $builder->addError(DiagnosticCode::ColumnCountMismatch, 'INSERT has more or fewer expressions than target columns', NameCodec::spanOf($rest));
            }
            self::checkInsertGeneratedWrites($targetCols, $targetSpans, $select, $visible, $builder);
        }

        return $targetCols;
    }

    /**
     * Checks that generated target columns in `INSERT` only receive explicit `DEFAULT` values.
     *
     * @param list<string> $targetCols
     * @param list<Span> $targetSpans
     */
    public static function checkInsertGeneratedWrites(array $targetCols, array $targetSpans, Node $select, VisibleRelation $visible, StatementAnalysisBuilder $builder): void
    {
        if ($targetCols === []) {
            return;
        }
        $values = DmlClauseBinder::directValuesClause($select);
        $valueExprRows = [];
        if ($values !== null) {
            $stack = [$values];
            while ($stack !== []) {
                $cur = array_pop($stack);
                foreach ($cur->children as $ch) {
                    if (!$ch instanceof Node) {
                        continue;
                    }
                    if ($ch->name === 'values_clause') {
                        $stack[] = $ch;
                    } elseif ($ch->name === 'expr_list') {
                        $valueExprRows[] = SelectBinder::collectExprList($ch);
                    }
                }
            }
        }
        foreach ($targetCols as $idx => $colName) {
            $field = Scope::findFieldInRelation($visible, $colName);
            if ($field === null || $field->sourceColumn === null || !$field->sourceColumn->generated) {
                continue;
            }
            $allDefault = $valueExprRows !== [];
            foreach ($valueExprRows as $row) {
                if (!isset($row[$idx]) || !self::isDefaultNode($row[$idx])) {
                    $allDefault = false;
                    break;
                }
            }
            if (!$allDefault) {
                $builder->addError(DiagnosticCode::GeneratedColumnWrite, 'Cannot insert a non-DEFAULT value into generated column "' . $colName . '"', $targetSpans[$idx]);
            }
        }
    }

    /**
     * Reports whether a CST expression or clause node represents PostgreSQL's `DEFAULT` keyword.
     */
    public static function isDefaultNode(?Node $node): bool
    {
        if ($node === null) {
            return false;
        }
        $tokens = $node->tokens();

        return count($tokens) === 1 && $tokens[0]->name === 'DEFAULT';
    }

    /**
     * Answers the `set_clause_list` nodes under a node that no other `set_clause_list` holds: the grammar
     * nests a list in the list that extends it, so each SET list is bound once, from its outermost node.
     *
     * @return list<Node>
     */
    public static function outermostSetLists(Node $node): array
    {
        $lists = $node->find('set_clause_list');
        $nested = [];
        foreach ($lists as $list) {
            foreach ($list->find('set_clause_list') as $inner) {
                if ($inner !== $list) {
                    $nested[spl_object_id($inner)] = true;
                }
            }
        }

        return array_values(array_filter($lists, static fn (Node $list): bool => !isset($nested[spl_object_id($list)])));
    }

    /**
     * Binds an `opt_on_conflict` clause, exposing the virtual `excluded` relation for `DO UPDATE`.
     *
     * The predicate of the conflict target (`ON CONFLICT (col) WHERE ...`) infers a partial unique index,
     * so it reads the target table alone; `excluded` is visible only to the `SET` list and its `WHERE`.
     */
    public static function bindOnConflict(Node $stmt, VisibleRelation $visible, Scope $targetScope, StatementAnalysisBuilder $builder, string $sql): void
    {
        $conflict = NameCodec::childNode($stmt, 'opt_on_conflict');
        if ($conflict === null) {
            return;
        }
        $excluded = new VisibleRelation('excluded', $visible->shape, $visible->tableRef, false, $visible->tableDecl);
        $conflictScope = $targetScope->withRelation($excluded);
        $target = NameCodec::childNode($conflict, 'opt_conf_expr');
        $targetWhere = $target === null ? null : NameCodec::childNode($target, 'where_clause');
        if ($targetWhere !== null) {
            ExprClauseBinder::bindClauseExpressions($targetWhere, $targetScope, $builder, $sql);
        }
        self::bindSetClauseList(NameCodec::childNode($conflict, 'set_clause_list'), $visible, $conflictScope, $builder, $sql);
        $updateWhere = NameCodec::childNode($conflict, 'where_clause');
        if ($updateWhere !== null) {
            ExprClauseBinder::bindClauseExpressions($updateWhere, $conflictScope, $builder, $sql);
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
            $rhs = NameCodec::childNode($clause, 'a_expr') ?? NameCodec::childNode($clause, 'c_expr');
            $isDefault = NameCodec::hasToken($clause, 'DEFAULT') || self::isDefaultNode($rhs);
            foreach ($clause->find('set_target') as $target) {
                $colId = NameCodec::childNode($target, 'ColId');
                if ($colId !== null) {
                    $cols[] = self::bindTargetColumn(NameCodec::extractName($colId), NameCodec::spanOf($colId), $visible, $builder, $scope->scopeId, $isDefault);
                }
            }
            if ($rhs !== null) {
                ExprBinder::bind($rhs, $scope, $builder, $sql);
            }
        }
        $duplicate = NameCodec::firstDuplicate(self::wholeColumnTargets($setList, 'set_target'));
        if ($duplicate !== null) {
            $builder->addError(DiagnosticCode::DuplicateColumn, 'Multiple assignments to same column "' . $duplicate . '"', NameCodec::spanOf($setList));
        }

        return $cols;
    }

    /**
     * Answers the columns a target list writes whole, in order.
     *
     * A target with a subscript or a field (`arr[1]`, `point.x`) writes part of a column, and PostgreSQL accepts
     * several of them on one column, so only targets without indirection are answered.
     *
     * @param string $itemName `insert_column_item` or `set_target`
     * @return list<string>
     */
    public static function wholeColumnTargets(Node $list, string $itemName): array
    {
        $names = [];
        foreach ($list->find($itemName) as $item) {
            $colId = NameCodec::childNode($item, 'ColId');
            $indirection = NameCodec::childNode($item, 'opt_indirection');
            if ($colId !== null && ($indirection === null || $indirection->tokens() === [])) {
                $names[] = NameCodec::extractName($colId);
            }
        }

        return $names;
    }

    /**
     * Binds a single write-target column name against the target relation and returns its normalized name.
     */
    public static function bindTargetColumn(string $name, Span $span, VisibleRelation $visible, StatementAnalysisBuilder $builder, ?int $scopeId = null, bool $allowGenerated = false): string
    {
        $field = Scope::findFieldInRelation($visible, $name);
        if ($field !== null) {
            $builder->addColumn(new ColumnReference($span, null, $name, $visible->resolutionKindFor($name), $field->sourceTable, $field->sourceColumn, $field->type, $field->nullability, $scopeId));
            if (!$allowGenerated && $field->sourceColumn !== null && $field->sourceColumn->generated) {
                $builder->addError(DiagnosticCode::GeneratedColumnWrite, 'Column "' . $name . '" can only be updated to DEFAULT', $span);
            }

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
