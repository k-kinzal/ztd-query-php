<?php

declare(strict_types=1);

namespace ZtdQuery;

use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\ShadowStore;
use ZtdQuery\Shadow\ShadowTransactions;
use ZtdQuery\Sql\TransactionEnd;
use ZtdQuery\Sql\TransactionStatement;
use ZtdQuery\Sql\TransactionTarget;

/**
 * Owns virtual rows, schema, transactions, and connection-local ZTD state.
 *
 * A session does not reflect a database, rewrite SQL, or execute statements.
 * @visibility public
 * @example Keep fixtures isolated from another session
 *     $first = new \ZtdQuery\Session();
 *     $second = new \ZtdQuery\Session();
 *     $first->store()->set('items', [['id' => 1]]);
 *     $second->store()->get('items') // => []
 *     $first->isEnabled() // => true
 */
final class Session
{
    private bool $enabled = true;
    private bool $aborted = false;
    private ?string $lastInsertId = null;

    private ?int $generatedKey = null;
    private readonly ShadowTransactions $transactions;

    /**
     * Start an isolated session, optionally with caller-provided fixtures and schema.
     */
    public function __construct(
        private readonly ShadowStore $store = new ShadowStore(),
        private readonly TableDefinitionRegistry $registry = new TableDefinitionRegistry(),
        private readonly ViewDefinitionSet $views = new ViewDefinitionSet(),
    ) {
        $this->transactions = new ShadowTransactions($store, $registry);
    }

    /**
     * Return the virtual row store.
     */
    public function store(): ShadowStore
    {
        return $this->store;
    }

    /**
     * Return the virtual table catalog.
     */
    public function registry(): TableDefinitionRegistry
    {
        return $this->registry;
    }

    /**
     * Return the reflected view definitions.
     */
    public function views(): ViewDefinitionSet
    {
        return $this->views;
    }

    /**
     * Remember a generated identity, retaining the previous one for other writes.
     */
    public function rememberInsertId(?string $identity): void
    {
        $this->lastInsertId = $identity ?? $this->lastInsertId;
    }

    /**
     * Remember the first key the last simulated write generated, or null when it generated none.
     */
    public function rememberGeneratedKey(?int $key): void
    {
        $this->generatedKey = $key;
    }

    /**
     * Answers the first key the last simulated write generated, read off the rows it produced, or null when it
     * generated none.
     *
     * It is what MySQL's LAST_INSERT_ID() takes after the write, when the write inserted a row.
     */
    public function generatedKey(): ?int
    {
        return $this->generatedKey;
    }

    /**
     * Enable ZTD behavior for this session.
     */
    public function enable(): void
    {
        $this->enabled = true;
    }

    /**
     * Disable ZTD behavior for this session.
     */
    public function disable(): void
    {
        $this->enabled = false;
    }

    /**
     * Check whether ZTD mode is enabled.
     */
    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * Provides the target used to apply transaction statements to shadow state.
     */
    public function transactions(): TransactionTarget
    {
        return $this->transactions;
    }

    /**
     * Starts a transaction over the shadow state.
     */
    public function beginTransaction(): void
    {
        $this->aborted = $this->isTransactionAborted();
        $this->transactions->begin();
    }

    /**
     * Keeps the current shadow state and discards transactional snapshots.
     *
     * A transaction a failed statement has aborted is rolled back instead, as
     * PostgreSQL rolls back an aborted transaction it is asked to commit.
     */
    public function commitTransaction(): void
    {
        if ($this->isTransactionAborted()) {
            $this->rollBackTransaction();

            return;
        }
        $this->transactions->commit();
    }

    /**
     * Restores the shadow state captured when the transaction began.
     */
    public function rollBackTransaction(): void
    {
        $this->aborted = false;
        $this->transactions->rollBack();
    }

    /**
     * Marks the open transaction aborted, as a database that aborts a transaction once a statement in it fails does.
     *
     * Nothing is marked when no transaction is open: a failed statement outside
     * one has nothing to abort.
     */
    public function abortTransaction(): void
    {
        $this->aborted = $this->transactions->isOpen();
    }

    /**
     * Reports whether the open transaction was aborted by a failed statement and not yet recovered.
     */
    public function isTransactionAborted(): bool
    {
        return $this->aborted && $this->transactions->isOpen();
    }

    /**
     * Reports whether a transaction is open over the shadow state.
     */
    public function inTransaction(): bool
    {
        return $this->transactions->isOpen();
    }

    /**
     * Answers the rows as they were when the open transaction began.
     *
     * @return ShadowStore|null The rows, or null when no transaction is open
     */
    public function transactionStart(): ?ShadowStore
    {
        return $this->transactions->start();
    }

    /**
     * Answers what a transaction statement would do to the open transaction, without carrying it out.
     */
    public function transactionOutcome(TransactionStatement $statement): TransactionEnd
    {
        return $this->transactions->outcomeOf($statement);
    }

    /**
     * Applies a parsed transaction statement to this session's shadow state.
     */
    public function applyTransactionStatement(TransactionStatement $statement): void
    {
        $outcome = $this->transactions->outcomeOf($statement);
        if ($this->isTransactionAborted() && $outcome->commits()) {
            $this->rollBackTransaction();

            return;
        }
        $statement->apply($this->transactions);
        if ($outcome->recovers() || !$this->transactions->isOpen()) {
            $this->aborted = false;
        }
    }

    /**
     * Answers the identity the last simulated insert would have been given.
     *
     * @return string|false The identity, or false when nothing has been inserted
     */
    public function lastInsertId(): string|false
    {
        return $this->lastInsertId ?? false;
    }

    /**
     * Answers what a table was described as, where something described it.
     *
     * @param string $tableName Table to answer for
     *
     * @return TableDefinition|null Its description, or null when nothing has described it
     */
    public function tableDefinition(string $tableName): ?TableDefinition
    {
        return $this->registry->get($tableName);
    }
}
