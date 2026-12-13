<?php

declare(strict_types=1);

namespace Tests\Fake;

use ZtdQuery\Rewrite\MultiRewritePlan;
use ZtdQuery\Rewrite\RewritePlan;
use ZtdQuery\Rewrite\SqlRewriter;
use ZtdQuery\Sql\TransactionStatement;

/**
 * Rewrites every statement to one fixed plan.
 */
final class PlannedRewriter implements SqlRewriter
{
    /**
     * Retain the plan every statement is rewritten to.
     */
    public function __construct(private readonly RewritePlan $plan)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function transactionStatement(string $sql): ?TransactionStatement
    {
        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function emptyResultSelect(): string
    {
        return 'SELECT 1 FROM DUAL WHERE FALSE';
    }

    /**
     * {@inheritDoc}
     */
    public function splitStatements(string $sql): array
    {
        return [$sql];
    }

    /**
     * {@inheritDoc}
     */
    public function rewrite(string $sql): RewritePlan
    {
        return $this->plan;
    }

    /**
     * {@inheritDoc}
     */
    public function rewriteMultiple(string $sql): MultiRewritePlan
    {
        return new MultiRewritePlan([$this->plan]);
    }
}
