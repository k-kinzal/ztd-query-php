<?php

declare(strict_types=1);

namespace ZtdQuery\Sql;

use Closure;

/**
 * Takes a transaction statement without carrying it out, to tell what it would do to the open transaction.
 *
 * A statement hands itself to a target rather than saying what it is, so the
 * question is asked the same way: it is handed this target, which changes
 * nothing and only notes whether what it was asked to do commits, whether it
 * may run once a statement in the transaction has failed, and whether it
 * recovers the transaction from that failure.
 */
final class TransactionEnd implements TransactionTarget
{
    private bool $commits = false;

    private bool $permittedAfterFailure = false;

    private bool $recovers = false;

    /**
     * @param bool $open Whether a transaction is open
     * @param Closure(string): (int|null) $positionOf Answers where a named savepoint is, 0 for the one that began the
     *     transaction, or null when none is declared under the name
     */
    public function __construct(private readonly bool $open, private readonly Closure $positionOf)
    {
    }

    /**
     * Reports whether the statement it was handed commits the open transaction.
     */
    public function commits(): bool
    {
        return $this->commits;
    }

    /**
     * Reports whether the statement may run in a transaction a failed statement has aborted.
     *
     * Only what ends the transaction or goes back to a savepoint may: COMMIT, which then rolls back, ROLLBACK and
     * ROLLBACK TO SAVEPOINT.
     */
    public function permittedAfterFailure(): bool
    {
        return $this->permittedAfterFailure;
    }

    /**
     * Reports whether the statement undoes the failure: a ROLLBACK, or a ROLLBACK TO a savepoint that is declared.
     */
    public function recovers(): bool
    {
        return $this->recovers;
    }

    /**
     * Notes that a BEGIN commits nothing.
     */
    public function begin(): void
    {
        $this->commits = false;
    }

    /**
     * Notes that a COMMIT commits the open transaction, if one is open, and may run after a failure.
     */
    public function commit(): void
    {
        $this->commits = $this->open;
        $this->permittedAfterFailure = true;
    }

    /**
     * Notes that a ROLLBACK commits nothing, may run after a failure, and recovers from it.
     */
    public function rollBack(): void
    {
        $this->commits = false;
        $this->permittedAfterFailure = true;
        $this->recovers = true;
    }

    /**
     * Notes that declaring a savepoint commits nothing.
     *
     * @param string $name Name it would be declared under
     */
    public function savepoint(string $name): void
    {
        $this->commits = false;
    }

    /**
     * Notes that rolling back to a savepoint commits nothing, may run after a failure, and recovers from it when the
     * savepoint is declared.
     *
     * @param string $name Savepoint it would go back to
     */
    public function rollBackTo(string $name): void
    {
        $this->commits = false;
        $this->permittedAfterFailure = true;
        $this->recovers = ($this->positionOf)($name) !== null;
    }

    /**
     * Notes that releasing the savepoint the transaction was begun by commits it.
     *
     * @param string $name Savepoint it would give up
     */
    public function release(string $name): void
    {
        $this->commits = ($this->positionOf)($name) === 0;
    }
}
