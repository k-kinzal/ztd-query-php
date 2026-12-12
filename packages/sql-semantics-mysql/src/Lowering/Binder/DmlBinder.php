<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Lowering\Binder;

use function array_map;
use function count;
use function in_array;
use function sprintf;

use SqlParser\Parser\Node;
use SqlSemantics\Binding\ColumnReference;
use SqlSemantics\Binding\ColumnResolutionKind;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Binding\WriteKind;
use SqlSemantics\Binding\WriteTarget;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\MySql\Lowering\NameCodec;
use SqlSemantics\Platform\MySql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Span;
use SqlSemantics\StatementKind;
use SqlSemantics\TypeHint;

use function strtolower;
use function strtoupper;

/**
 * Binds MySQL DML statements (`INSERT`, `REPLACE`, `UPDATE`, `DELETE`) including multi-table joins and `ON DUPLICATE KEY UPDATE`.
 *
 * @visibility SqlSemantics\Platform\MySql\Lowering
 */
final class DmlBinder
{
    /**
     * Creates a DML binder backed by the shared statement analysis builder and query binder.
     *
     * @param StatementAnalysisBuilder $builder      Accumulator for write targets, columns, and diagnostics.
     * @param SelectBinder   $selectBinder Query binder supplying FROM, CTE, clause, and expression binders.
     */
    public function __construct(
        private readonly StatementAnalysisBuilder $builder,
        private readonly SelectBinder $selectBinder,
    ) {
    }

    /**
     * Binds an `INSERT` or `REPLACE` statement (`VALUES`, `SET`, `SELECT`, and optional `ON DUPLICATE KEY UPDATE`).
     */
    public function bindInsert(Node $node, Scope $scope, bool $isReplace): void
    {
        $this->builder->statementKind = $isReplace ? StatementKind::Replace : StatementKind::Insert;
        $tableIdent = DmlClauseBinder::findInsertTableIdent($node);
        if ($tableIdent === null) {
            return;
        }
        $targetScope = $this->selectBinder->fromBinder()->bindBareTableIdent($tableIdent, $scope, null, true);
        $targetRel = $targetScope->relations[count($targetScope->relations) - 1] ?? null;
        $targetRef = $targetRel?->tableRef;
        $targetCols = $this->bindInsertBody($node, $scope, $targetScope, $targetRel);
        $duplicate = NameCodec::firstDuplicate($targetCols);
        if ($duplicate !== null) {
            $this->builder->addError(DiagnosticCode::DuplicateColumn, sprintf("Column '%s' specified twice.", $duplicate), NameCodec::spanOf($node));
        }
        $onDup = NameCodec::firstChild($node, ['opt_insert_update_list', 'opt_insert_update', 'insert_update_list']);
        if ($onDup !== null) {
            $dupList = in_array($onDup->name, ['opt_insert_update_list', 'opt_insert_update'], true)
                ? NameCodec::firstChild($onDup, ['update_list', 'insert_update_list'])
                : $onDup;
            [$rowAlias, $rowAliasColumns] = DmlClauseBinder::extractRowAlias($node);
            $valueScope = $rowAlias !== null && $targetRel !== null ? $targetScope->withRelation(VisibleRelation::rowAlias($rowAlias, $rowAliasColumns, $targetCols, $targetRel)) : $targetScope;
            if ($dupList !== null) {
                $this->bindUpdateList($dupList, $targetScope, $valueScope);
            }
        }
        if ($targetRef !== null) {
            $this->builder->addWrite(new WriteTarget(NameCodec::spanOf($node), $isReplace ? WriteKind::Replace : WriteKind::Insert, $targetRef, $targetCols));
            $this->builder->addWriteClause(DmlClauseBinder::buildInsertClause($node, $isReplace, $targetRef, $targetCols, $scope->scopeId));
        }
    }

    /**
     * Binds the source section (`VALUES`, `SET`, or `SELECT`) of an `INSERT`/`REPLACE` statement across 5.6–9.x grammars.
     *
     * @return list<string>
     */
    public function bindInsertBody(Node $node, Scope $scope, Scope $targetScope, ?VisibleRelation $targetRel): array
    {
        $targetCols = [];
        $ctor = NameCodec::firstChild($node, ['insert_from_constructor', 'insert_field_spec']);
        if ($ctor !== null) {
            $colList = NameCodec::firstChild($ctor, ['insert_columns', 'fields']);
            if ($colList !== null) {
                $targetCols = $this->bindInsertColumns($colList, $targetRel, $targetScope->scopeId);
            }
            $legacySet = NameCodec::firstChild($ctor, ['ident_eq_list']);
            if ($legacySet !== null) {
                return $this->bindUpdateList($legacySet, $targetScope);
            }
            $values = NameCodec::firstChild($ctor, ['insert_values']);
            if ($values !== null) {
                $legacySelect = NameCodec::firstChild($values, ['create_select', 'select_init', 'query_expression']);
                if ($legacySelect !== null) {
                    $this->checkGeneratedColumnList($targetCols, $targetRel, NameCodec::spanOf($values));
                    $this->selectBinder->bindQuery($legacySelect, $scope);
                } else {
                    $this->checkGeneratedInsertValues($values, $targetCols, $targetRel);
                    $this->selectBinder->exprBinder()->bind($values, $targetScope);
                }
            }
        }
        $setList = NameCodec::firstChild($node, ['update_list', 'ident_eq_list']);
        if ($setList !== null) {
            return $this->bindUpdateList($setList, $targetScope);
        }
        $querySrc = NameCodec::firstChild($node, ['insert_query_expression', 'query_expression', 'select_init', 'create_select']);
        if ($querySrc !== null) {
            $colList = NameCodec::firstChild($querySrc, ['insert_columns', 'fields']);
            if ($colList !== null) {
                $targetCols = $this->bindInsertColumns($colList, $targetRel, $targetScope->scopeId);
            }
            $this->checkGeneratedColumnList($targetCols, $targetRel, NameCodec::spanOf($querySrc));
            $this->selectBinder->bindQuery($querySrc, $scope);
        }

        return $targetCols;
    }

    /**
     * Binds an `UPDATE` statement (single-table or multi-table JOIN, with optional CTE, WHERE, ORDER BY, LIMIT).
     */
    public function bindUpdate(Node $node, Scope $scope): void
    {
        $this->builder->statementKind = StatementKind::Update;
        $withNode = NameCodec::firstChild($node, ['opt_with_clause', 'with_clause']);
        $activeScope = $withNode !== null ? $this->selectBinder->cteBinder()->bindWithClause($withNode, $scope) : $scope;
        $tableList = NameCodec::firstChild($node, ['table_reference_list', 'join_table_list']);
        $updateScope = $tableList !== null ? $this->selectBinder->fromBinder()->bindFromClause($tableList, $activeScope) : $activeScope;
        $setList = NameCodec::firstChild($node, ['update_list']);
        $assignedByRelation = $setList !== null ? $this->bindUpdateListByRelation($setList, $updateScope) : [];
        $this->selectBinder->clauseBinder()->bindClauses($node, $updateScope);
        $targets = [];
        foreach ($updateScope->relations as $idx => $rel) {
            $cols = $assignedByRelation[$idx] ?? null;
            if ($cols !== null || count($updateScope->relations) === 1) {
                $targets[$idx] = $cols ?? [];
            }
        }
        $targetRefs = $this->bindWriteTargets($node, $updateScope, $targets, WriteKind::Update);
        if ($targetRefs !== [] || ($setList !== null && $updateScope->hasRelationOfUnknownColumns())) {
            $this->builder->addWriteClause(DmlClauseBinder::buildUpdateClause($node, $targetRefs, $activeScope->scopeId));
        }
    }


    /**
     * Binds a single-table or multi-table `DELETE` statement (with optional CTE, USING, WHERE, ORDER BY, LIMIT).
     */
    public function bindDelete(Node $node, Scope $scope): void
    {
        $this->builder->statementKind = StatementKind::Delete;
        $withNode = NameCodec::firstChild($node, ['opt_with_clause', 'with_clause']);
        $activeScope = $withNode !== null ? $this->selectBinder->cteBinder()->bindWithClause($withNode, $scope) : $scope;
        $body = NameCodec::firstChild($node, ['single_multi']) ?? $node;
        $tableList = NameCodec::firstChild($body, ['table_reference_list', 'join_table_list']);
        $singleTable = NameCodec::firstChild($body, ['table_ident']);
        if ($tableList !== null) {
            $deleteScope = $this->selectBinder->fromBinder()->bindFromClause($tableList, $activeScope);
        } elseif ($singleTable !== null) {
            $aliasNode = NameCodec::firstChild($body, ['opt_table_alias', 'table_alias']);
            $alias = $aliasNode !== null ? NameCodec::alias($aliasNode) : null;
            $deleteScope = $this->selectBinder->fromBinder()->bindBareTableIdent($singleTable, $activeScope, $alias, false);
        } else {
            $deleteScope = $activeScope;
        }
        $this->selectBinder->clauseBinder()->bindClauses($body, $deleteScope);
        $targetAliases = $this->extractDeleteTargetAliases($body);
        $targets = [];
        foreach ($deleteScope->relations as $idx => $rel) {
            if ($targetAliases === [] || in_array($rel->alias, $targetAliases, true)) {
                $targets[$idx] = [];
            }
        }
        $targetRefs = $this->bindWriteTargets($node, $deleteScope, $targets, WriteKind::Delete);
        if ($targetRefs !== []) {
            $this->builder->addWriteClause(DmlClauseBinder::buildDeleteClause($node, $targetRefs, $activeScope->scopeId));
        }
    }

    /**
     * Records the relations an `UPDATE` or `DELETE` writes and answers their table references.
     *
     * Each target becomes a write target and its table reference is marked as written. MySQL rejects a CTE or a
     * derived table named as a target with error 1288 ("The target table ... is not updatable"), even when its query
     * could be merged; such a target is reported with `NonUpdatableTarget` and is not a write target.
     *
     * @param array<int, list<string>> $targets Assigned column names of each target, keyed by its index in the scope
     * @return list<TableReference>
     */
    public function bindWriteTargets(Node $node, Scope $scope, array $targets, WriteKind $kind): array
    {
        $span = NameCodec::spanOf($node);
        $targetRefs = [];
        foreach ($targets as $idx => $cols) {
            $rel = $scope->relations[$idx];
            if ($rel->tableRef === null || $rel->tableRef->resolution === TableResolutionKind::CommonTable) {
                $message = sprintf('The target table %s of the %s is not updatable.', $rel->alias, strtoupper($kind->value));
                $this->builder->addError(DiagnosticCode::NonUpdatableTarget, $message, $rel->tableRef !== null ? $rel->tableRef->span : $span);

                continue;
            }
            $ref = $this->builder->markWriteTarget($rel->tableRef);
            $targetRefs[] = $ref;
            $this->builder->addWrite(new WriteTarget($span, $kind, $ref, $cols));
        }

        return $targetRefs;
    }

    /**
     * Binds explicit INSERT target columns against the target relation and returns their names.
     *
     * @return list<string>
     */
    public function bindInsertColumns(Node $colList, ?VisibleRelation $targetRel, ?int $scopeId = null): array
    {
        $cols = [];
        foreach (NameCodec::flattenList($colList, ['insert_column', 'insert_ident', 'simple_ident_nospvar', 'ident']) as $colNode) {
            $parts = NameCodec::identParts($colNode);
            $colName = $parts !== [] ? $parts[count($parts) - 1] : NameCodec::ident($colNode);
            $cols[] = $colName;
            $span = NameCodec::spanOf($colNode);
            if ($targetRel === null) {
                continue;
            }
            $field = Scope::findFieldInRelation($targetRel, $colName);
            if ($field !== null) {
                $this->builder->addColumn(new ColumnReference(
                    $span,
                    null,
                    $colName,
                    $targetRel->resolutionKindFor($colName),
                    $targetRel->tableDecl,
                    $field->sourceColumn,
                    $field->type,
                    $field->nullability,
                    $scopeId,
                ));
            } elseif ($targetRel->shape->complete) {
                $this->builder->addColumn(new ColumnReference($span, null, $colName, ColumnResolutionKind::Missing, $targetRel->tableDecl, null, TypeHint::unknown(), Nullability::Unknown, $scopeId));
                $this->builder->addError(DiagnosticCode::UnknownColumn, sprintf("Unknown column '%s' in field list.", $colName), $span);
            } else {
                $this->builder->addColumn(new ColumnReference($span, null, $colName, ColumnResolutionKind::Undeclared, $targetRel->tableDecl, null, TypeHint::unknown(), Nullability::Unknown, $scopeId));
            }
        }

        return $cols;
    }

    /**
     * Binds all `col = expr` elements of an `update_list`, `ident_eq_list`, `insert_update_list`, or `load_data_set_list` and returns the assigned column names.
     *
     * @param ?Scope $valueScope Scope of the assigned values when it differs from that of the assigned columns.
     * @return list<string>
     */
    public function bindUpdateList(Node $updateList, Scope $scope, ?Scope $valueScope = null): array
    {
        $cols = [];
        foreach ($this->bindUpdateListByRelation($updateList, $scope, $valueScope) as $relCols) {
            foreach ($relCols as $col) {
                $cols[] = $col;
            }
        }

        return $cols;
    }

    /**
     * Binds all `col = expr` elements, checks generated-column writes, and returns assigned column names grouped by relation index.
     *
     * The values of `ON DUPLICATE KEY UPDATE` also see the row alias of the statement, which the assigned columns do not.
     *
     * @param ?Scope $valueScope Scope of the assigned values when it differs from that of the assigned columns.
     * @return array<int, list<string>>
     */
    public function bindUpdateListByRelation(Node $updateList, Scope $scope, ?Scope $valueScope = null): array
    {
        $byRel = [];
        foreach (NameCodec::flattenList($updateList, ['update_elem', 'ident_eq_value', 'insert_update_elem', 'load_data_set_elem']) as $elem) {
            $lhs = NameCodec::firstChild($elem, ['simple_ident_nospvar', 'simple_ident', 'ident']);
            $rhs = NameCodec::firstChild($elem, ['expr_or_default', 'expr']);
            $isDefault = $rhs !== null && strtoupper(NameCodec::tokenText($rhs)) === 'DEFAULT';
            if ($lhs !== null) {
                $this->selectBinder->exprBinder()->bindColumnRef($lhs, $scope);
                $parts = NameCodec::identParts($lhs);
                if ($parts !== []) {
                    $colName = $parts[count($parts) - 1];
                    $qualifier = count($parts) >= 2 ? $parts[count($parts) - 2] : null;
                    $relIdx = $this->resolveAssignedRelationIndex($scope, $qualifier, $colName);
                    if ($relIdx !== null) {
                        $byRel[$relIdx][] = $colName;
                        $this->checkGeneratedColumnWrite($scope->relations[$relIdx], $colName, NameCodec::spanOf($lhs), $isDefault);
                    }
                }
            }
            if ($rhs !== null) {
                $this->selectBinder->exprBinder()->bind($rhs, $valueScope ?? $scope);
            }
        }

        return $byRel;
    }

    /**
     * Resolves the index in `$scope->relations` targeted by an assignment LHS (`qualifier.col` or `col`).
     */
    public function resolveAssignedRelationIndex(Scope $scope, ?string $qualifier, string $colName): ?int
    {
        if ($qualifier !== null) {
            foreach ($scope->relations as $idx => $rel) {
                if (strtolower($rel->alias) === strtolower($qualifier)) {
                    return $idx;
                }
            }

            return null;
        }
        foreach ($scope->relations as $idx => $rel) {
            if (Scope::findFieldInRelation($rel, $colName) !== null) {
                return $idx;
            }
        }

        return count($scope->relations) === 1 ? 0 : null;
    }

    /**
     * Reports `GeneratedColumnWrite` if a non-`DEFAULT` write targets a generated column on `$rel`.
     */
    public function checkGeneratedColumnWrite(?VisibleRelation $rel, string $colName, Span $span, bool $isDefault): void
    {
        if ($isDefault || $rel === null) {
            return;
        }
        $colDecl = Scope::findFieldInRelation($rel, $colName)?->sourceColumn;
        if ($colDecl !== null && $colDecl->generated) {
            $this->builder->addError(
                DiagnosticCode::GeneratedColumnWrite,
                sprintf("The value specified for generated column '%s' is not allowed.", $colName),
                $span,
            );
        }
    }

    /**
     * Checks explicit or positional `INSERT ... VALUES` rows for non-`DEFAULT` writes into generated columns.
     *
     * @param list<string> $targetCols
     */
    public function checkGeneratedInsertValues(Node $valuesNode, array $targetCols, ?VisibleRelation $targetRel): void
    {
        if ($targetRel === null || $targetRel->tableDecl === null) {
            return;
        }
        $valuesList = NameCodec::firstChild($valuesNode, ['values_list']);
        if ($valuesList === null) {
            return;
        }
        $colNames = $targetCols !== []
            ? $targetCols
            : array_map(static fn ($col): string => $col->name, $targetRel->tableDecl->columns);
        foreach (NameCodec::flattenList($valuesList, ['row_value', 'values_row', 'no_braces']) as $rowNode) {
            $optValues = NameCodec::firstChild($rowNode, ['opt_values', 'values']);
            $inner = $optValues !== null && $optValues->name === 'opt_values'
                ? NameCodec::firstChild($optValues, ['values'])
                : $optValues;
            if ($inner === null) {
                continue;
            }
            foreach (NameCodec::flattenList($inner, ['expr_or_default', 'expr']) as $idx => $valNode) {
                $colName = $colNames[$idx] ?? null;
                if ($colName === null) {
                    continue;
                }
                $isDefault = strtoupper(NameCodec::tokenText($valNode)) === 'DEFAULT';
                $this->checkGeneratedColumnWrite($targetRel, $colName, NameCodec::spanOf($valNode), $isDefault);
            }
        }
    }

    /**
     * Checks an explicit `INSERT (cols) SELECT ...` target column list for generated columns.
     *
     * @param list<string> $targetCols
     */
    public function checkGeneratedColumnList(array $targetCols, ?VisibleRelation $targetRel, Span $span): void
    {
        if ($targetRel === null || $targetRel->tableDecl === null) {
            return;
        }
        $colNames = $targetCols !== []
            ? $targetCols
            : array_map(static fn ($col): string => $col->name, $targetRel->tableDecl->columns);
        foreach ($colNames as $colName) {
            $this->checkGeneratedColumnWrite($targetRel, $colName, $span, false);
        }
    }

    /**
     * Extracts target alias names listed in a multi-table `DELETE t1, t2 FROM ...` statement.
     *
     * @return list<string>
     */
    public function extractDeleteTargetAliases(Node $deleteNode): array
    {
        $refList = NameCodec::firstChild($deleteNode, ['table_alias_ref_list', 'table_wild_list']);
        if ($refList === null) {
            return [];
        }
        $aliases = [];
        foreach (NameCodec::flattenList($refList, ['table_ident_opt_wild', 'table_wild_one']) as $item) {
            [, $name] = NameCodec::tableIdent($item);
            $aliases[] = $name;
        }

        return $aliases;
    }
}
