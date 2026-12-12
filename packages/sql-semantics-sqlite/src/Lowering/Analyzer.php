<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\Sqlite\Lowering;

use SqlParser\Lexer\Token;
use SqlParser\Parser\Node;
use SqlSemantics\Binding\QueryScopeKind;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\DmlBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\ExprBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\Scope;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\SelectBinder;
use SqlSemantics\Schema\Catalog;
use SqlSemantics\StatementAnalysis;
use SqlSemantics\StatementKind;

/**
 * Orchestrates CST verification against the 4-role production ledger and builds the SQLite semantic `StatementAnalysis`.
 *
 * @visibility SqlSemantics\Platform\Sqlite
 */
final class Analyzer
{
    /**
     * Analyzes a parsed SQLite CST against an explicit schema catalog and returns its `StatementAnalysis`.
     */
    public static function analyze(Node $tree, string $sql, Catalog $catalog, Productions $productions): StatementAnalysis
    {
        ProductionLedger::verifyTree($tree, $productions);
        $builder = new StatementAnalysisBuilder(NameCodec::spanOf($tree));
        $scope = new Scope($catalog);
        $ecmd = self::firstEcmd($tree);
        if ($ecmd === null) {
            return $builder->build();
        }
        $isExplain = NameCodec::childNode($ecmd, 'explain') !== null;
        $cmdx = NameCodec::childNode($ecmd, 'cmdx');
        $cmd = $cmdx !== null ? NameCodec::childNode($cmdx, 'cmd') : null;
        if ($cmd !== null) {
            $rootScopeId = $builder->openScope(null, QueryScopeKind::Root, NameCodec::spanOf($cmd));
            self::dispatchCmd($cmd, $scope->withId($rootScopeId), $builder, $sql);
        }
        if ($isExplain) {
            $builder->statementKind = StatementKind::Explain;
        }
        $analysis = $builder->build();
        BindingVerifier::verify($tree, $analysis);

        return $analysis;
    }

    /**
     * Finds the first non-empty `ecmd` CST node in `input -> cmdlist -> ecmd`.
     */
    public static function firstEcmd(Node $tree): ?Node
    {
        foreach ($tree->find('ecmd') as $ecmd) {
            if (NameCodec::childNode($ecmd, 'cmdx') !== null) {
                return $ecmd;
            }
        }

        return null;
    }

    /**
     * Dispatches a SQLite `cmd` CST node to its corresponding statement binder.
     */
    public static function dispatchCmd(Node $cmd, Scope $scope, StatementAnalysisBuilder $builder, string $sql): void
    {
        $select = NameCodec::childNode($cmd, 'select');
        if ($select !== null && NameCodec::childNode($cmd, 'insert_cmd') === null && !NameCodec::hasToken($cmd, 'VIEW')) {
            $builder->statementKind = StatementKind::Select;
            $builder->resultShape = SelectBinder::bindSelect($select, $scope, $builder, $sql);

            return;
        }
        if (NameCodec::childNode($cmd, 'insert_cmd') !== null) {
            DmlBinder::bindInsert($cmd, $scope, $builder, $sql);

            return;
        }
        if (NameCodec::hasToken($cmd, 'UPDATE')) {
            DmlBinder::bindUpdate($cmd, $scope, $builder, $sql);

            return;
        }
        if (NameCodec::hasToken($cmd, 'DELETE')) {
            DmlBinder::bindDelete($cmd, $scope, $builder, $sql);

            return;
        }
        self::dispatchDdlOrControl($cmd, $scope, $builder, $sql);
    }

    /**
     * Dispatches DDL, transaction, session, and admin commands.
     */
    public static function dispatchDdlOrControl(Node $cmd, Scope $scope, StatementAnalysisBuilder $builder, string $sql): void
    {
        if (NameCodec::childNode($cmd, 'create_table') !== null) {
            DdlBinder::bindCreateTable($cmd, $scope, $builder, $sql);

            return;
        }
        if (NameCodec::hasToken($cmd, 'VIEW') && NameCodec::childNode($cmd, 'createkw') !== null) {
            DdlBinder::bindCreateView($cmd, $scope, $builder, $sql);

            return;
        }
        if (NameCodec::hasToken($cmd, 'ALTER')) {
            DdlBinder::bindAlterTable($cmd, $scope, $builder, $sql);

            return;
        }
        if (NameCodec::hasToken($cmd, 'DROP')) {
            DdlBinder::bindDrop($cmd, $scope, $builder);

            return;
        }
        if (NameCodec::hasToken($cmd, 'INDEX') && NameCodec::childNode($cmd, 'createkw') !== null) {
            DdlBinder::bindCreateIndex($cmd, $scope, $builder, $sql);

            return;
        }
        if (NameCodec::childNode($cmd, 'trigger_decl') !== null) {
            DdlBinder::bindCreateTrigger($cmd, $scope, $builder, $sql);

            return;
        }
        if (NameCodec::childNode($cmd, 'create_vtab') !== null) {
            DdlBinder::bindCreateVtab($cmd, $scope, $builder);

            return;
        }
        self::dispatchControlCmd($cmd, $scope, $builder, $sql);
    }

    /**
     * Binds the file name, schema name or key of `ATTACH` or `DETACH`.
     *
     * SQLite reads an operand that is a bare identifier, in parentheses or not, as the string it spells
     * (`resolveAttachExpr()` in SQLite's `attach.c`): `ATTACH aux AS x` attaches the file `aux` as the schema `x`.
     * Any other operand is an expression, bound with no table in scope.
     */
    public static function bindAttachOperand(Node $expr, Scope $scope, StatementAnalysisBuilder $builder, string $sql): void
    {
        if (self::isBareIdentifier($expr)) {
            return;
        }
        ExprBinder::bindExpr($expr, $scope, $builder, $sql);
    }

    /**
     * Tells whether an expression is a single identifier, in any number of parentheses.
     */
    public static function isBareIdentifier(Node $expr): bool
    {
        $children = $expr->children;
        if (count($children) === 3 && $children[1] instanceof Node && $children[1]->name === 'expr'
            && $children[0] instanceof Token && $children[0]->name === 'LP'
        ) {
            return self::isBareIdentifier($children[1]);
        }

        return count($children) === 1 && $children[0] instanceof Token && $children[0]->name !== 'VARIABLE';
    }

    /**
     * Classifies SQLite transaction, PRAGMA, ATTACH/DETACH, VACUUM, REINDEX, and ANALYZE statements.
     */
    public static function dispatchControlCmd(Node $cmd, Scope $scope, StatementAnalysisBuilder $builder, string $sql): void
    {
        if (NameCodec::hasToken($cmd, 'BEGIN') || NameCodec::hasToken($cmd, 'COMMIT') || NameCodec::hasToken($cmd, 'END') || NameCodec::hasToken($cmd, 'ROLLBACK') || NameCodec::hasToken($cmd, 'SAVEPOINT') || NameCodec::hasToken($cmd, 'RELEASE')) {
            $builder->statementKind = StatementKind::Transaction;

            return;
        }
        if (NameCodec::hasToken($cmd, 'PRAGMA') || NameCodec::hasToken($cmd, 'ATTACH') || NameCodec::hasToken($cmd, 'DETACH')) {
            $builder->statementKind = StatementKind::Session;
            foreach (NameCodec::childNodes($cmd, 'expr') as $expr) {
                self::bindAttachOperand($expr, $scope, $builder, $sql);
            }
            $keyOpt = NameCodec::childNode($cmd, 'key_opt');
            if ($keyOpt !== null) {
                $keyExpr = NameCodec::childNode($keyOpt, 'expr');
                if ($keyExpr !== null) {
                    self::bindAttachOperand($keyExpr, $scope, $builder, $sql);
                }
            }

            return;
        }
        $builder->statementKind = StatementKind::Admin;
        $nm = NameCodec::childNode($cmd, 'nm');
        $dbnm = NameCodec::childNode($cmd, 'dbnm');
        if ($nm !== null && $dbnm !== null) {
            DdlBinder::recordObjectRef(NameCodec::fromNmAndDbnm($nm, $dbnm), NameCodec::coverSpan([$nm, $dbnm]), $scope, $builder);
        }
        $vinto = NameCodec::childNode($cmd, 'vinto');
        if ($vinto !== null) {
            $vintoExpr = NameCodec::childNode($vinto, 'expr');
            if ($vintoExpr !== null) {
                ExprBinder::bindExpr($vintoExpr, $scope, $builder, $sql);
            }
        }
    }
}
