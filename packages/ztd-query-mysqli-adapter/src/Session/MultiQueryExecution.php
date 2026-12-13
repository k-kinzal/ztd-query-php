<?php

declare(strict_types=1);

namespace ZtdQuery\Adapter\Mysqli\Session;

use mysqli_result;
use ZtdQuery\Adapter\Mysqli\ZtdMysqliException;

/**
 * Runs the statements of mysqli::multi_query() against the shadow session of a connection.
 *
 * @visibility ZtdQuery\Adapter\Mysqli
 */
final class MultiQueryExecution
{
    /**
     * @var list<string>|null
     */
    private ?array $pending = null;

    /**
     * Run the statements of the connection's multi_query() calls.
     */
    public function __construct(private readonly ConnectionExecution $connection)
    {
    }

    /**
     * End the sequence multi_query() started, as another query on the connection does.
     */
    public function stop(): void
    {
        $this->pending = null;
    }

    /**
     * Run several statements, as mysqli::multi_query() does, one at a time.
     *
     * Each statement is rewritten only after the ones before it have been applied to the
     * session, so it sees their writes. The first runs now, as real_query() runs it; each
     * of the rest runs when next_result() moves to it. As natively, the answer is whether
     * the first statement succeeded, and a statement that fails ends the sequence.
     *
     * @throws ZtdMysqliException When ZTD cannot rewrite the statement or apply what it read back.
     */
    public function multiQuery(string $query): bool
    {
        $this->pending = null;
        if (!$this->connection->executor()->session()->isEnabled()) {
            return mysqli_multi_query($this->connection->native(), $query);
        }
        $statements = $this->connection->executor()->splitStatements($query);
        if ($statements === []) {
            return mysqli_multi_query($this->connection->native(), $query);
        }
        $this->pending = $statements;

        return $this->nextResult();
    }

    /**
     * Whether a statement of the sequence multi_query() started is still to run.
     */
    public function moreResults(): bool
    {
        if ($this->pending === null) {
            return mysqli_more_results($this->connection->native());
        }

        return $this->pending !== [];
    }

    /**
     * Run the next statement of the sequence multi_query() started.
     *
     * A read result the caller did not take is discarded first, as the native
     * connection discards it.
     *
     * @throws ZtdMysqliException When ZTD cannot rewrite the statement or apply what it read back.
     */
    public function nextResult(): bool
    {
        if ($this->pending === null) {
            return mysqli_next_result($this->connection->native());
        }
        $statement = array_shift($this->pending);
        if ($statement === null) {
            return false;
        }
        $remaining = $this->pending;
        $this->pending = [];
        $unread = $this->connection->native()->field_count > 0 ? mysqli_store_result($this->connection->native()) : false;
        if ($unread instanceof mysqli_result) {
            $unread->free();
        }
        $succeeded = $this->connection->realQuery($statement);
        $this->pending = $succeeded ? $remaining : [];

        return $succeeded;
    }
}
