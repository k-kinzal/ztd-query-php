<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Lowering\Binder;

use function count;

use SqlParser\Parser\Node;
use SqlSemantics\Overlay\Binding\ColumnReference;
use SqlSemantics\Overlay\Binding\ColumnResolutionKind;
use SqlSemantics\Overlay\Binding\WriteKind;
use SqlSemantics\Overlay\Binding\WriteTarget;
use SqlSemantics\Overlay\Diagnostic\DiagnosticCode;
use SqlSemantics\Overlay\Nullability;
use SqlSemantics\Overlay\StatementKind;
use SqlSemantics\Overlay\TypeHint;
use SqlSemantics\Platform\MySql\Lowering\NameCodec;
use SqlSemantics\Platform\MySql\Lowering\OverlayBuilder;

/**
 * Binds MySQL DML statements (`INSERT`, `REPLACE`, `UPDATE`, `DELETE`) including multi-table joins and `ON DUPLICATE KEY UPDATE`.
 *
 * @visibility SqlSemantics\Platform\MySql\Lowering
 */
final class DmlBinder
{
    /**
     * Creates a DML binder backed by the shared overlay builder and query binder.
     *
     * @param OverlayBuilder $builder      Accumulator for write targets, columns, and diagnostics.
     * @param SelectBinder   $selectBinder Query binder supplying FROM, CTE, clause, and expression binders.
     */
    public function __construct(
        private readonly OverlayBuilder $builder,
        private readonly SelectBinder $selectBinder,
    ) {
    }

    /**
     * Binds an `INSERT` or `REPLACE` statement (`VALUES`, `SET`, `SELECT`, and optional `ON DUPLICATE KEY UPDATE`).
     */
    public function bindInsert(Node $node, Scope $scope, bool $isReplace): void
    {
        $this->builder->statementKind = $isReplace ? StatementKind::Replace : StatementKind::Insert;
        $tableIdent = NameCodec::firstChild($node, ['table_ident']);
        if ($tableIdent === null) {
            return;
        }
        $targetScope = $this->selectBinder->fromBinder()->bindBareTableIdent($tableIdent, $scope, null, true);
        $targetRel = $targetScope->relations[count($targetScope->relations) - 1] ?? null;
        $targetRef = $targetRel?->tableRef;
        $targetCols = [];
        $ctor = NameCodec::firstChild($node, ['insert_from_constructor']);
        if ($ctor !== null) {
            $colList = NameCodec::firstChild($ctor, ['insert_columns', 'fields']);
            if ($colList !== null) {
                $targetCols = $this->bindInsertColumns($colList, $targetRel);
            }
            $values = NameCodec::firstChild($ctor, ['insert_values']);
            if ($values !== null) {
                $this->selectBinder->exprBinder()->bind($values, $targetScope);
            }
        }
        $setList = NameCodec::firstChild($node, ['update_list']);
        if ($setList !== null) {
            $targetCols = $this->bindUpdateList($setList, $targetScope);
        }
        $querySrc = NameCodec::firstChild($node, ['insert_query_expression', 'query_expression', 'select_init']);
        if ($querySrc !== null) {
            $colList = NameCodec::firstChild($querySrc, ['insert_columns', 'fields']);
            if ($colList !== null) {
                $targetCols = $this->bindInsertColumns($colList, $targetRel);
            }
            $this->selectBinder->bindQuery($querySrc, $scope);
        }
        $onDup = NameCodec::firstChild($node, ['opt_insert_update_list', 'insert_update_list']);
        if ($onDup !== null) {
            $dupList = $onDup->name === 'opt_insert_update_list' ? NameCodec::firstChild($onDup, ['update_list']) : $onDup;
            if ($dupList !== null) {
                $this->bindUpdateList($dupList, $targetScope);
            }
        }
        if ($targetRef !== null) {
            $this->builder->addWrite(new WriteTarget(
                NameCodec::spanOf($node),
                $isReplace ? WriteKind::Replace : WriteKind::Insert,
                $targetRef,
                $targetCols,
            ));
        }
    }

    /**
     * Binds an `UPDATE` statement (single-table or multi-table JOIN, with optional CTE, WHERE, ORDER BY, LIMIT).
     */
    public function bindUpdate(Node $node, Scope $scope): void
    {
        $this->builder->statementKind = StatementKind::Update;
        $withNode = NameCodec::firstChild($node, ['opt_with_clause', 'with_clause']);
        $activeScope = $withNode !== null ? $this->selectBinder->cteBinder()->bindWithClause($withNode, $scope) : $scope;
        $tableList = NameCodec::firstChild($node, ['table_reference_list']);
        $updateScope = $tableList !== null ? $this->selectBinder->fromBinder()->bindFromClause($tableList, $activeScope, true) : $activeScope;
        $setList = NameCodec::firstChild($node, ['update_list']);
        $writtenCols = $setList !== null ? $this->bindUpdateList($setList, $updateScope) : [];
        $this->selectBinder->clauseBinder()->bindClauses($node, $updateScope);
        $span = NameCodec::spanOf($node);
        foreach ($updateScope->relations as $rel) {
            if ($rel->tableRef !== null) {
                $this->builder->addWrite(new WriteTarget($span, WriteKind::Update, $rel->tableRef, $writtenCols));
            }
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
        $tableList = NameCodec::firstChild($node, ['table_reference_list']);
        $singleTable = NameCodec::firstChild($node, ['table_ident']);
        if ($tableList !== null) {
            $deleteScope = $this->selectBinder->fromBinder()->bindFromClause($tableList, $activeScope, true);
        } elseif ($singleTable !== null) {
            $aliasNode = NameCodec::firstChild($node, ['opt_table_alias', 'table_alias']);
            $alias = $aliasNode !== null ? NameCodec::alias($aliasNode) : null;
            $deleteScope = $this->selectBinder->fromBinder()->bindBareTableIdent($singleTable, $activeScope, $alias, true);
        } else {
            $deleteScope = $activeScope;
        }
        $this->selectBinder->clauseBinder()->bindClauses($node, $deleteScope);
        $span = NameCodec::spanOf($node);
        $targetAliases = $this->extractDeleteTargetAliases($node);
        foreach ($deleteScope->relations as $rel) {
            if ($rel->tableRef === null) {
                continue;
            }
            if ($targetAliases === [] || in_array($rel->alias, $targetAliases, true)) {
                $this->builder->addWrite(new WriteTarget($span, WriteKind::Delete, $rel->tableRef));
            }
        }
    }

    /**
     * Binds explicit INSERT target columns against the target relation and returns their names.
     *
     * @return list<string>
     */
    public function bindInsertColumns(Node $colList, ?VisibleRelation $targetRel): array
    {
        $cols = [];
        foreach (NameCodec::flattenList($colList, ['insert_column', 'simple_ident_nospvar', 'ident']) as $colNode) {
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
                ));
            } elseif ($targetRel->shape->complete) {
                $this->builder->addColumn(new ColumnReference($span, null, $colName, ColumnResolutionKind::Missing, $targetRel->tableDecl, null, TypeHint::unknown(), Nullability::Unknown));
                $this->builder->addError(DiagnosticCode::UnknownColumn, sprintf("Unknown column '%s' in field list.", $colName), $span);
            } else {
                $this->builder->addColumn(new ColumnReference($span, null, $colName, ColumnResolutionKind::Undeclared, $targetRel->tableDecl, null, TypeHint::unknown(), Nullability::Unknown));
            }
        }

        return $cols;
    }

    /**
     * Binds all `col = expr` elements of an `update_list` and returns the assigned column names.
     *
     * @return list<string>
     */
    public function bindUpdateList(Node $updateList, Scope $scope): array
    {
        $cols = [];
        foreach (NameCodec::flattenList($updateList, ['update_elem']) as $elem) {
            $lhs = NameCodec::firstChild($elem, ['simple_ident_nospvar', 'simple_ident', 'ident']);
            if ($lhs !== null) {
                $this->selectBinder->exprBinder()->bindColumnRef($lhs, $scope);
                $parts = NameCodec::identParts($lhs);
                if ($parts !== []) {
                    $cols[] = $parts[count($parts) - 1];
                }
            }
            $rhs = NameCodec::firstChild($elem, ['expr_or_default', 'expr']);
            if ($rhs !== null) {
                $this->selectBinder->exprBinder()->bind($rhs, $scope);
            }
        }

        return $cols;
    }

    /**
     * Extracts target alias names listed in a multi-table `DELETE t1, t2 FROM ...` statement.
     *
     * @return list<string>
     */
    public function extractDeleteTargetAliases(Node $deleteNode): array
    {
        $refList = NameCodec::firstChild($deleteNode, ['table_alias_ref_list']);
        if ($refList === null) {
            return [];
        }
        $aliases = [];
        foreach (NameCodec::flattenList($refList, ['table_ident_opt_wild']) as $item) {
            [, $name] = NameCodec::tableIdent($item);
            $aliases[] = $name;
        }

        return $aliases;
    }
}
