<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Lowering;

use function array_push;
use function count;
use function in_array;

use RuntimeException;
use SqlParser\Parser\Node;
use SqlSemantics\Binding\QueryScopeKind;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Clause\UpdateClause;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\StatementAnalysis;
use SqlSemantics\StatementKind;

use function trim;

/**
 * Verifies at runtime that binder output accounts for CST structure, scope hierarchy, and write-target invariants.
 *
 * @visibility SqlSemantics\Platform\MySql\Lowering
 */
final class BindingVerifier
{
    /**
     * Verifies scope integrity, write-target validity, and CST-to-binding accountability for a MySQL statement.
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
     * A CommonTable scope must carry the CTE name as its label. The name may be zero-length, because MySQL accepts
     * `WITH `` AS (SELECT 1) SELECT 2`, so only a missing label is an error.
     *
     * @throws RuntimeException When scope identifiers or references are inconsistent
     */
    public static function verifyScopes(StatementAnalysis $analysis): void
    {
        $scopeIds = [];
        foreach ($analysis->scopes as $scope) {
            if ($scope->id < 1 || isset($scopeIds[$scope->id])) {
                throw new RuntimeException('Invalid or duplicate MySQL query scope id: ' . $scope->id);
            }
            if ($scope->parentId !== null && !isset($scopeIds[$scope->parentId])) {
                throw new RuntimeException('Query scope parent id not found: ' . $scope->parentId);
            }
            if ($scope->kind === QueryScopeKind::CommonTable && $scope->label === null) {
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
                throw new RuntimeException('MySQL write target resolved to a CTE: ' . $write->table->name->toString());
            }
        }
        foreach ($analysis->writeClauses as $clause) {
            if ($clause instanceof UpdateClause) {
                foreach ($clause->targets as $target) {
                    if ($target->resolution === TableResolutionKind::CommonTable) {
                        throw new RuntimeException('MySQL UpdateClause target resolved to a CTE: ' . $target->name->toString());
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
        $stmt = Analyzer::extractStatement($tree);
        if ($stmt === null || in_array($stmt->name, ['explain_stmt', 'describe_stmt', 'describe'], true)) {
            return;
        }
        if (in_array($stmt->name, ['insert_stmt', 'insert', 'replace_stmt', 'replace', 'update_stmt', 'update', 'delete_stmt', 'delete'], true) && (!in_array($analysis->kind, [StatementKind::Insert, StatementKind::Replace, StatementKind::Update, StatementKind::Delete], true) || ($analysis->writeClauses === [] && !self::reportsRejectedTarget($analysis)))) {
            throw new RuntimeException('MySQL DML statement was not bound with write clauses.');
        }
        if ($analysis->kind === StatementKind::CreateTable && $stmt->find('field_def') !== [] && (count($analysis->declarations) !== 1 || $analysis->declarations[0]->columns === [])) {
            throw new RuntimeException('MySQL CREATE TABLE with field_def produced no bound column declarations.');
        }
        if (in_array($analysis->kind, [StatementKind::Select, StatementKind::Insert, StatementKind::Replace, StatementKind::Update, StatementKind::Delete], true)) {
            $cstCteCount = count($stmt->find('common_table_expr'));
            if (count($analysis->ctes) !== $cstCteCount) {
                throw new RuntimeException('MySQL CTE binding mismatch: CST has ' . $cstCteCount . ', bound ' . count($analysis->ctes));
            }
        }
        if (in_array($analysis->kind, [StatementKind::Select, StatementKind::Insert, StatementKind::Replace, StatementKind::Update, StatementKind::Delete, StatementKind::CreateView], true)) {
            self::verifyTableFactors($stmt, $analysis);
        }
    }

    /**
     * Answers whether the analysis reports a target the statement cannot write, which leaves the statement without a write clause.
     *
     * Such a target is a CTE or a derived table (`NonUpdatableTarget`), or a target of a multi-table `DELETE` that names
     * no table of its `FROM` clause (`UnknownDeleteTarget`), that is listed twice, or that names two (`DuplicateAlias`).
     */
    public static function reportsRejectedTarget(StatementAnalysis $analysis): bool
    {
        foreach ($analysis->diagnostics as $diagnostic) {
            if (in_array($diagnostic->code, [DiagnosticCode::NonUpdatableTarget, DiagnosticCode::UnknownDeleteTarget, DiagnosticCode::DuplicateAlias], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Verifies that every table named in a FROM or JOIN item is covered by a bound table reference.
     *
     * @throws RuntimeException When a table named in a FROM or JOIN item was never bound
     */
    public static function verifyTableFactors(Node $stmt, StatementAnalysis $analysis): void
    {
        foreach (self::factorTables($stmt) as $ident) {
            $span = NameCodec::spanOf($ident);
            $covered = false;
            foreach ($analysis->tableReferences as $ref) {
                if ($ref->span->start <= $span->start && $span->end <= $ref->span->end) {
                    $covered = true;
                    break;
                }
            }
            if (!$covered) {
                throw new RuntimeException('MySQL table in a FROM or JOIN item was not bound: ' . trim($ident->toString(), " \n\r\t\v\x00"));
            }
        }
    }

    /**
     * Collects the `table_ident` nodes that name a table inside a FROM or JOIN item (`table_factor` or `single_table`).
     *
     * @return list<Node>
     */
    public static function factorTables(Node $node): array
    {
        $found = [];
        foreach ($node->children as $child) {
            if (!$child instanceof Node) {
                continue;
            }
            if ($child->name === 'table_ident' && in_array($node->name, ['table_factor', 'single_table'], true)) {
                $found[] = $child;
            }
            array_push($found, ...self::factorTables($child));
        }

        return $found;
    }
}
