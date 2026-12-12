<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Lowering;

use function in_array;

use SqlParser\Parser\Node;
use SqlSemantics\Binding\QueryScopeKind;
use SqlSemantics\Platform\MySql\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\DmlBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\LoadDataBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\Scope;
use SqlSemantics\Platform\MySql\Lowering\Binder\SelectBinder;
use SqlSemantics\Schema\Catalog;
use SqlSemantics\StatementAnalysis;
use SqlSemantics\StatementKind;

/**
 * Top-level CST-anchored analyzer for MySQL 5.6–9.1 parse trees.
 *
 * Unwraps both MySQL 8.0–9.1 (`start_entry > sql_statement > simple_statement_or_begin`)
 * and MySQL 5.6–5.7 (`query > verb_clause > statement`) roots and dispatches to specialized binders.
 *
 * @visibility SqlSemantics\Platform\MySql
 */
final class Analyzer
{
    /**
     * Creates a MySQL CST analyzer bound to a read-only schema catalog.
     *
     * @param Catalog          $catalog          Read-only catalog of declared tables and views.
     * @param bool             $backslashEscapes Whether backslash escapes are active in string literals.
     * @param Productions|null $productions      Optional grammar production table for runtime ledger verification.
     * @param bool             $derivedIgnoresDatabase Whether a database named before a CTE or derived table is ignored (MySQL before 9.1) rather than rejected (9.1 and later).
     */
    public function __construct(
        private readonly Catalog $catalog,
        private readonly bool $backslashEscapes = true,
        private readonly ?Productions $productions = null,
        private readonly bool $derivedIgnoresDatabase = true,
    ) {
    }

    /**
     * Analyzes a parsed MySQL CST into an immutable semantic `StatementAnalysis`.
     */
    public function analyze(Node $tree): StatementAnalysis
    {
        if ($this->productions !== null) {
            ProductionLedger::verifyTree($tree, $this->productions);
        }
        $builder = new StatementAnalysisBuilder(NameCodec::spanOf($tree));
        $stmt = self::extractStatement($tree);
        if ($stmt === null) {
            $builder->statementKind = StatementKind::Admin;

            return $builder->build();
        }
        $rootScopeId = $builder->openScope(QueryScopeKind::Root, NameCodec::spanOf($stmt));
        $scope = new Scope($this->catalog, [], [], null, $rootScopeId, $this->derivedIgnoresDatabase);
        $selectBinder = new SelectBinder($builder);
        $dmlBinder = new DmlBinder($builder, $selectBinder);
        $ddlBinder = new DdlBinder($builder, $selectBinder, $this->backslashEscapes);
        $this->dispatchStatement($stmt, $scope, $builder, $selectBinder, $dmlBinder, $ddlBinder);
        $analysis = $builder->build();
        BindingVerifier::verify($tree, $analysis);

        return $analysis;
    }

    /**
     * Dispatches a single unwrapped MySQL statement CST node to the appropriate semantic binder.
     */
    public function dispatchStatement(
        Node $stmt,
        Scope $scope,
        StatementAnalysisBuilder $builder,
        SelectBinder $selectBinder,
        DmlBinder $dmlBinder,
        DdlBinder $ddlBinder,
    ): void {
        $name = $stmt->name;
        if (in_array($name, ['select_stmt', 'select', 'query_expression'], true)) {
            $builder->statementKind = StatementKind::Select;
            $builder->resultShape = $selectBinder->bindQuery($stmt, $scope);

            return;
        }
        if ($this->dispatchDml($stmt, $scope, $dmlBinder) || $this->dispatchDdl($stmt, $scope, $ddlBinder)) {
            return;
        }
        if (in_array($name, ['explain_stmt', 'describe_stmt', 'describe'], true)) {
            $this->bindExplain($stmt, $scope, $builder, $selectBinder, $dmlBinder, $ddlBinder);

            return;
        }
        $builder->statementKind = self::classifyUtility($name);
        if ($name === 'load_stmt' || $name === 'load') {
            (new LoadDataBinder($selectBinder, $dmlBinder))->bind($stmt, $scope);

            return;
        }
        $selectBinder->exprBinder()->bindChildren($stmt->children, $scope);
    }

    /**
     * Dispatches INSERT, REPLACE, UPDATE, and DELETE statement nodes (including legacy 5.6 names).
     */
    public function dispatchDml(Node $stmt, Scope $scope, DmlBinder $dmlBinder): bool
    {
        if (in_array($stmt->name, ['insert_stmt', 'insert', 'replace_stmt', 'replace'], true)) {
            $dmlBinder->bindInsert($stmt, $scope, $stmt->name === 'replace_stmt' || $stmt->name === 'replace');

            return true;
        }
        if ($stmt->name === 'update_stmt' || $stmt->name === 'update') {
            $dmlBinder->bindUpdate($stmt, $scope);

            return true;
        }
        if ($stmt->name === 'delete_stmt' || $stmt->name === 'delete') {
            $dmlBinder->bindDelete($stmt, $scope);

            return true;
        }

        return false;
    }

    /**
     * Dispatches CREATE, ALTER, DROP, RENAME, and TRUNCATE statement nodes.
     */
    public function dispatchDdl(Node $stmt, Scope $scope, DdlBinder $ddlBinder): bool
    {
        if (in_array($stmt->name, ['create_table_stmt', 'create_index_stmt', 'create'], true)) {
            $ddlBinder->bindCreate($stmt, $scope);

            return true;
        }
        if ($stmt->name === 'alter_table_stmt' || $stmt->name === 'alter') {
            $ddlBinder->bindAlterTable($stmt, $scope);

            return true;
        }
        if (in_array($stmt->name, ['drop_table_stmt', 'drop_view_stmt', 'drop_index_stmt', 'drop'], true)) {
            $ddlBinder->bindDrop($stmt, $scope);

            return true;
        }
        if (in_array($stmt->name, ['rename', 'truncate_stmt', 'truncate'], true)) {
            $ddlBinder->bindRenameOrTruncate($stmt, $scope);

            return true;
        }

        return false;
    }

    /**
     * Binds an `EXPLAIN` or `DESCRIBE` statement, recursively analyzing its inner explainable query/DML when present.
     */
    public function bindExplain(
        Node $stmt,
        Scope $scope,
        StatementAnalysisBuilder $builder,
        SelectBinder $selectBinder,
        DmlBinder $dmlBinder,
        DdlBinder $ddlBinder,
    ): void {
        $inner = DdlBinder::findDescendant($stmt, ['select_stmt', 'select', 'insert_stmt', 'insert', 'replace_stmt', 'replace', 'update_stmt', 'update', 'delete_stmt', 'delete']);
        if ($inner !== null) {
            $this->dispatchStatement($inner, $scope, $builder, $selectBinder, $dmlBinder, $ddlBinder);
        } else {
            $tableIdent = DdlBinder::findDescendant($stmt, ['table_ident']);
            if ($tableIdent !== null) {
                $ddlBinder->recordTableLookup($tableIdent, NameCodec::qualifiedTableName($tableIdent), $scope);
            }
        }
        $builder->statementKind = StatementKind::Explain;
        $builder->resultShape = null;
    }

    /**
     * Unwraps the grammar root (`start_entry` in 8.0+ or `query` in 5.6/5.7) to the concrete statement node.
     */
    public static function extractStatement(Node $root): ?Node
    {
        $cur = $root;
        $wrappers = ['start_entry', 'sql_statement', 'simple_statement_or_begin', 'simple_statement', 'query', 'verb_clause', 'statement'];
        while (in_array($cur->name, $wrappers, true)) {
            $next = null;
            foreach ($cur->children as $child) {
                if ($child instanceof Node) {
                    $next = $child;
                    break;
                }
            }
            if ($next === null) {
                return null;
            }
            $cur = $next;
        }

        return $cur;
    }

    /**
     * Classifies non-DML, non-DDL utility statements (transactions, session variables, SHOW, admin).
     */
    public static function classifyUtility(string $stmtName): StatementKind
    {
        if (in_array($stmtName, ['begin_stmt', 'begin', 'start', 'commit', 'rollback', 'savepoint', 'release', 'lock', 'unlock', 'xa'], true)) {
            return StatementKind::Transaction;
        }
        if (in_array($stmtName, ['set', 'use_command', 'use', 'set_resource_group_stmt', 'set_role_stmt'], true)) {
            return StatementKind::Session;
        }
        if (str_starts_with($stmtName, 'create_') || str_starts_with($stmtName, 'alter_') || str_starts_with($stmtName, 'drop_')) {
            return StatementKind::Ddl;
        }
        if (in_array($stmtName, ['grant', 'revoke', 'call_stmt', 'call', 'do_stmt', 'do', 'prepare', 'execute', 'deallocate', 'handler_stmt', 'load_stmt'], true)) {
            return StatementKind::ObjectCommand;
        }

        return StatementKind::Admin;
    }
}
