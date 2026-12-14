<?php

declare(strict_types=1);

namespace Tests\Fake;

use ZtdQuery\Rewrite\MultiRewritePlan;
use ZtdQuery\Rewrite\RewritePlan;
use ZtdQuery\Rewrite\RewriteStateCommitter;
use ZtdQuery\Rewrite\SqlRewriter;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Shadow\Mutation\InsertIdDialect;
use ZtdQuery\Shadow\Mutation\MutationImpact;
use ZtdQuery\Shadow\Row\GeneratedKeys;
use ZtdQuery\Sql\TransactionStatement;

/**
 * Rewrites as the rewriter it wraps does, and reports as the identity what it was asked with, so a test can see
 * what reached the dialect; it keeps the keys its state was last committed with.
 */
final class InsertIdRewriter implements SqlRewriter, InsertIdDialect, RewriteStateCommitter
{
    /**
     * The keys the state was last committed with, or null before it is committed.
     */
    public ?GeneratedKeys $committed = null;

    /**
     * @param SqlRewriter $rewriter Rewriter every statement goes to
     */
    public function __construct(private readonly SqlRewriter $rewriter)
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
     * Answers the generated key, the number of new rows in the column the table numbers, and the table's columns.
     */
    public function insertIdOf(?int $generatedKey, MutationImpact $impact, ?TableDefinition $table): string
    {
        if ($table === null) {
            return 'unknown';
        }
        $column = array_key_first($table->identityStrategies);

        return sprintf(
            '%s:%d:%s',
            $generatedKey ?? 'none',
            $column !== null ? $impact->newRowCount($column) : -1,
            implode(',', $table->columns),
        );
    }

    /**
     * Keeps the keys the state is committed with.
     */
    public function commitRewriteState(GeneratedKeys $generated = new GeneratedKeys()): void
    {
        $this->committed = $generated;
    }
}
