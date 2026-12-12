<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\PostgreSql\Lowering;

use SqlParser\Parser\Node;
use SqlSemantics\Binding\QueryScopeKind;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\DmlBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\ExprBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\Scope;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\SelectBinder;
use SqlSemantics\Schema\Catalog;
use SqlSemantics\StatementAnalysis;
use SqlSemantics\StatementKind;

/**
 * Orchestrates CST verification against the 4-role production ledger and builds the PostgreSQL semantic `StatementAnalysis`.
 *
 * @visibility SqlSemantics\Platform\PostgreSql
 */
final class Analyzer
{
    /**
     * Analyzes a parsed PostgreSQL CST against an explicit schema catalog and returns its `StatementAnalysis`.
     */
    public static function analyze(Node $tree, string $sql, Catalog $catalog, Productions $productions): StatementAnalysis
    {
        ProductionLedger::verifyTree($tree, $productions);
        $builder = new StatementAnalysisBuilder(NameCodec::spanOf($tree));
        $scope = new Scope($catalog);
        $stmt = self::firstStmt($tree);
        if ($stmt === null) {
            return $builder->build();
        }
        self::dispatchStmt($stmt, $scope, $builder, $sql);
        $analysis = $builder->build();
        BindingVerifier::verify($tree, $analysis);

        return $analysis;
    }

    /**
     * Finds the first concrete statement node inside `parse_toplevel -> stmtmulti -> toplevel_stmt [-> stmt]`.
     */
    public static function firstStmt(Node $tree): ?Node
    {
        foreach ($tree->find('toplevel_stmt') as $top) {
            foreach ($top->children as $child) {
                if (!$child instanceof Node) {
                    continue;
                }
                if ($child->name !== 'stmt') {
                    return $child;
                }
                foreach ($child->children as $inner) {
                    if ($inner instanceof Node) {
                        return $inner;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Dispatches a concrete PostgreSQL statement node (`SelectStmt`, `InsertStmt`, etc.) to its binder.
     */
    public static function dispatchStmt(Node $stmt, Scope $scope, StatementAnalysisBuilder $builder, string $sql): void
    {
        if ($stmt->name === 'SelectStmt') {
            $builder->statementKind = StatementKind::Select;
            $rootScope = $scope->withScopeId($builder->openScope(QueryScopeKind::Root, $scope->scopeId, NameCodec::spanOf($stmt)));
            $builder->resultShape = SelectBinder::bindSelect($stmt, $rootScope, $builder, $sql);

            return;
        }
        if ($stmt->name === 'ExplainStmt') {
            $explainable = NameCodec::childNode($stmt, 'ExplainableStmt');
            if ($explainable !== null) {
                foreach ($explainable->children as $child) {
                    if ($child instanceof Node) {
                        self::dispatchStmt($child, $scope, $builder, $sql);
                    }
                }
            }
            $builder->statementKind = StatementKind::Explain;

            return;
        }
        if ($stmt->name === 'InsertStmt' || $stmt->name === 'UpdateStmt' || $stmt->name === 'DeleteStmt' || $stmt->name === 'MergeStmt') {
            $rootScope = $scope->withScopeId($builder->openScope(QueryScopeKind::Root, $scope->scopeId, NameCodec::spanOf($stmt)));
            match ($stmt->name) {
                'InsertStmt' => DmlBinder::bindInsert($stmt, $rootScope, $builder, $sql),
                'UpdateStmt' => DmlBinder::bindUpdate($stmt, $rootScope, $builder, $sql),
                'DeleteStmt' => DmlBinder::bindDelete($stmt, $rootScope, $builder, $sql),
                'MergeStmt' => DmlBinder::bindMerge($stmt, $rootScope, $builder, $sql),
            };

            return;
        }
        self::dispatchDdlOrControl($stmt, $scope, $builder, $sql);
    }

    /**
     * Dispatches DDL, transaction, session, and admin statement nodes.
     */
    public static function dispatchDdlOrControl(Node $stmt, Scope $scope, StatementAnalysisBuilder $builder, string $sql): void
    {
        match ($stmt->name) {
            'CreateStmt' => DdlBinder::bindCreateTable($stmt, $scope, $builder, $sql),
            'CreateAsStmt' => DdlBinder::bindCreateTableAs($stmt, $scope, $builder, $sql),
            'ViewStmt' => DdlBinder::bindCreateView($stmt, $scope, $builder, $sql, false),
            'CreateMatViewStmt' => DdlBinder::bindCreateView($stmt, $scope, $builder, $sql, true),
            'AlterTableStmt' => DdlBinder::bindAlterTable($stmt, $scope, $builder),
            'RenameStmt' => DdlBinder::bindRename($stmt, $scope, $builder),
            'DropStmt' => DdlBinder::bindDrop($stmt, $scope, $builder),
            'IndexStmt' => DdlBinder::bindCreateIndex($stmt, $scope, $builder, $sql),
            default => self::bindControlOrObject($stmt, $scope, $builder),
        };
    }

    /**
     * Classifies transaction, session, admin, and generic object-command statements and records table/parameter references.
     */
    public static function bindControlOrObject(Node $stmt, Scope $scope, StatementAnalysisBuilder $builder): void
    {
        $builder->statementKind = match ($stmt->name) {
            'TransactionStmt', 'TransactionStmtLegacy', 'LockStmt', 'ConstraintsSetStmt' => StatementKind::Transaction,
            'VariableSetStmt', 'VariableResetStmt', 'VariableShowStmt', 'DiscardStmt', 'PrepareStmt', 'ExecuteStmt', 'DeallocateStmt' => StatementKind::Session,
            'VacuumStmt', 'AnalyzeStmt', 'ClusterStmt', 'ReindexStmt', 'CheckPointStmt', 'CopyStmt', 'TruncateStmt', 'RefreshMatViewStmt' => StatementKind::Admin,
            default => StatementKind::ObjectCommand,
        };
        foreach ($stmt->find('relation_expr') as $rel) {
            DdlBinder::recordObjectRef(NameCodec::qualifiedName($rel), NameCodec::spanOf($rel), $scope, $builder);
        }
        ExprBinder::bindParametersIn($stmt, $builder);
    }
}
