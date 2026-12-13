<?php

declare(strict_types=1);

namespace Tests\Fake;

use Throwable;
use ZtdQuery\Exception\Database\DatabaseError;
use ZtdQuery\Exception\Database\ErrorDialect;
use ZtdQuery\Exception\SimulationException;
use ZtdQuery\Rewrite\MultiRewritePlan;
use ZtdQuery\Rewrite\RewritePlan;
use ZtdQuery\Rewrite\SqlRewriter;
use ZtdQuery\Sql\TransactionStatement;

/**
 * Refuses every statement with the same exception, and words refusals as FakeErrorDialect does.
 */
final class RefusingDialectRewriter implements SqlRewriter, ErrorDialect
{
    private readonly FakeErrorDialect $errors;

    /**
     * @param Throwable $refusal What every rewrite throws
     */
    public function __construct(private readonly Throwable $refusal)
    {
        $this->errors = new FakeErrorDialect();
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
        return 'SELECT 1 WHERE 0';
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
        throw $this->refusal;
    }

    /**
     * {@inheritDoc}
     */
    public function rewriteMultiple(string $sql): MultiRewritePlan
    {
        throw $this->refusal;
    }

    /**
     * {@inheritDoc}
     */
    public function refusal(SimulationException $refusal): ?DatabaseError
    {
        return $this->errors->refusal($refusal);
    }

    /**
     * {@inheritDoc}
     */
    public function raisedRefusal(string $message): ?DatabaseError
    {
        return $this->errors->raisedRefusal($message);
    }
}
