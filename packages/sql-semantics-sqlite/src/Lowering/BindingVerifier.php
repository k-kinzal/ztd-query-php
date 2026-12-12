<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\Sqlite\Lowering;

use function count;
use function in_array;

use RuntimeException;
use SqlParser\Parser\Node;
use SqlSemantics\Binding\QueryScopeKind;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Clause\UpdateClause;
use SqlSemantics\StatementAnalysis;
use SqlSemantics\StatementKind;

/**
 * Verifies at runtime that binder output accounts for CST structure, scope hierarchy, and write-target invariants.
 *
 * @visibility SqlSemantics\Platform\Sqlite\Lowering
 */
final class BindingVerifier
{
    /**
     * Verifies scope integrity, write-target validity, and CST-to-binding accountability for a SQLite statement.
     *
     * @throws RuntimeException When a structural or binder-visitation invariant is violated
     */
    public static function verify(Node $tree, StatementAnalysis $analysis): void
    {
        self::verifyScopes($analysis);
        self::verifyWriteTargets($analysis);
        self::verifyCstAccountability($tree, $analysis);
    }

    /**
     * Verifies that scopes are 1-based, form a valid parent tree, and cover every scopeId reference.
     *
     * @throws RuntimeException When scope identifiers or references are inconsistent
     */
    public static function verifyScopes(StatementAnalysis $analysis): void
    {
        $scopeIds = [];
        foreach ($analysis->scopes as $scope) {
            if ($scope->id < 1 || isset($scopeIds[$scope->id])) {
                throw new RuntimeException('Invalid or duplicate SQLite query scope id: ' . $scope->id);
            }
            if ($scope->parentId !== null && !isset($scopeIds[$scope->parentId])) {
                throw new RuntimeException('Query scope parent id not found: ' . $scope->parentId);
            }
            if ($scope->kind === QueryScopeKind::CommonTable && ($scope->label === null || $scope->label === '')) {
                throw new RuntimeException('CommonTable scope missing label for scope id: ' . $scope->id);
            }
            $scopeIds[$scope->id] = true;
        }
        $referenced = [];
        foreach ($analysis->tableReferences as $ref) {
            $referenced[] = $ref->scopeId;
        }
        foreach ($analysis->columnReferences as $ref) {
            $referenced[] = $ref->scopeId;
        }
        foreach ($analysis->ctes as $cte) {
            $referenced[] = $cte->scopeId;
        }
        foreach ($analysis->writeTargets as $write) {
            $referenced[] = $write->table->scopeId;
        }
        foreach ($referenced as $scopeId) {
            if ($scopeId !== null && !isset($scopeIds[$scopeId])) {
                throw new RuntimeException('Semantic binding references unknown scope id: ' . $scopeId);
            }
        }
    }

    /**
     * Verifies that no DML write target resolves to a CTE rather than a physical or unresolved table.
     *
     * @throws RuntimeException When a write target resolves to a CTE
     */
    public static function verifyWriteTargets(StatementAnalysis $analysis): void
    {
        foreach ($analysis->writeTargets as $write) {
            if ($write->table->resolution === TableResolutionKind::CommonTable) {
                throw new RuntimeException('SQLite write target resolved to a CTE: ' . $write->table->name->toString());
            }
        }
        foreach ($analysis->writeClauses as $clause) {
            if ($clause instanceof UpdateClause) {
                foreach ($clause->targets as $target) {
                    if ($target->resolution === TableResolutionKind::CommonTable) {
                        throw new RuntimeException('SQLite UpdateClause target resolved to a CTE: ' . $target->name->toString());
                    }
                }
            }
        }
    }

    /**
     * Verifies that DML, CREATE TABLE, and CTE CST nodes were actually visited and bound.
     *
     * @throws RuntimeException When a CST construct was silently dropped by the binders
     */
    public static function verifyCstAccountability(Node $tree, StatementAnalysis $analysis): void
    {
        $ecmd = Analyzer::firstEcmd($tree);
        if ($ecmd === null || NameCodec::childNode($ecmd, 'explain') !== null) {
            return;
        }
        $cmdx = NameCodec::childNode($ecmd, 'cmdx');
        $cmd = $cmdx !== null ? NameCodec::childNode($cmdx, 'cmd') : null;
        if ($cmd === null) {
            return;
        }
        $isDml = NameCodec::childNode($cmd, 'insert_cmd') !== null || NameCodec::hasToken($cmd, 'UPDATE') || NameCodec::hasToken($cmd, 'DELETE');
        if ($isDml && (!in_array($analysis->kind, [StatementKind::Insert, StatementKind::Replace, StatementKind::Update, StatementKind::Delete], true) || $analysis->writeClauses === [] || $analysis->writeTargets === [])) {
            throw new RuntimeException('SQLite DML statement was not bound with write clauses and targets.');
        }
        if (NameCodec::childNode($cmd, 'create_table') !== null && $cmd->find('columnname') !== [] && ($analysis->kind !== StatementKind::CreateTable || count($analysis->declarations) !== 1 || $analysis->declarations[0]->columns === [])) {
            throw new RuntimeException('SQLite CREATE TABLE with columns produced no bound column declarations.');
        }
        if (in_array($analysis->kind, [StatementKind::Select, StatementKind::Insert, StatementKind::Replace, StatementKind::Update, StatementKind::Delete], true)) {
            $cstCteCount = count($cmd->find('wqitem'));
            if (count($analysis->ctes) !== $cstCteCount) {
                throw new RuntimeException('SQLite CTE binding mismatch: CST has ' . $cstCteCount . ', bound ' . count($analysis->ctes));
            }
        }
    }
}
