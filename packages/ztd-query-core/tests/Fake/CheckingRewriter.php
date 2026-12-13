<?php

declare(strict_types=1);

namespace Tests\Fake;

use ZtdQuery\Exception\SimulationException;
use ZtdQuery\Rewrite\CheckConstraintDialect;
use ZtdQuery\Rewrite\MultiRewritePlan;
use ZtdQuery\Rewrite\RewritePlan;
use ZtdQuery\Rewrite\SqlRewriter;
use ZtdQuery\Schema\CheckConstraint;
use ZtdQuery\Sql\TransactionStatement;

/**
 * Rewriter of a dialect that can tell whether rows keep their CHECK constraints.
 */
final class CheckingRewriter implements SqlRewriter, CheckConstraintDialect
{
    /**
     * Wraps a rewriter and a dialect.
     */
    public function __construct(private readonly SqlRewriter $rewriter, private readonly CheckConstraintDialect $dialect = new FakeCheckDialect())
    {
    }

    /**
     * {@inheritDoc}
     */
    public function transactionStatement(string $sql): ?TransactionStatement
    {
        return $this->rewriter->transactionStatement($sql);
    }

    /**
     * {@inheritDoc}
     */
    public function emptyResultSelect(): string
    {
        return $this->rewriter->emptyResultSelect();
    }

    /**
     * {@inheritDoc}
     */
    public function splitStatements(string $sql): array
    {
        return $this->rewriter->splitStatements($sql);
    }

    /**
     * {@inheritDoc}
     */
    public function rewrite(string $sql): RewritePlan
    {
        return $this->rewriter->rewrite($sql);
    }

    /**
     * {@inheritDoc}
     */
    public function rewriteMultiple(string $sql): MultiRewritePlan
    {
        return $this->rewriter->rewriteMultiple($sql);
    }

    /**
     * {@inheritDoc}
     */
    public function checkQuery(string $tableName, array $checks): string
    {
        return $this->dialect->checkQuery($tableName, $checks);
    }

    /**
     * {@inheritDoc}
     */
    public function failingRowQuery(string $tableName, array $columns): ?string
    {
        return $this->dialect->failingRowQuery($tableName, $columns);
    }

    /**
     * {@inheritDoc}
     */
    public function checkViolation(string $sql, string $tableName, CheckConstraint $check, bool $altered, ?array $failingRow = null): SimulationException
    {
        return $this->dialect->checkViolation($sql, $tableName, $check, $altered, $failingRow);
    }
}
