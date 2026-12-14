<?php

declare(strict_types=1);

namespace ZtdQuery\Adapter\Mysqli\Session;

use mysqli;
use mysqli_result;
use mysqli_stmt;
use ZtdQuery\Adapter\Mysqli\ZtdMysqliException;
use ZtdQuery\Connection\Exception\DatabaseException;
use ZtdQuery\ExecuteResult;
use ZtdQuery\QueryExecutor;
use ZtdQuery\Rewrite\RewritePlan;

/**
 * Coordinates native execution and shadow post-processing for a prepared statement.
 *
 * @visibility ZtdQuery\Adapter\Mysqli
 */
final class StatementExecution
{
    private ?ExecuteResult $result = null;

    /**
     * Retain the statement, the session it runs against, and the plan of the SQL it was prepared with.
     *
     * The statement may be a subclass that overrides its methods, so it is driven
     * through the native mysqli_stmt_* functions. Given the connection the statement
     * belongs to, an execution sets its LAST_INSERT_ID() to the session's first.
     */
    public function __construct(private readonly mysqli_stmt $statement, private readonly QueryExecutor $executor, private ?RewritePlan $plan = null, private readonly ?mysqli $connection = null)
    {
    }

    /**
     * Return the result of shadow post-processing.
     */
    public function result(): ?ExecuteResult
    {
        return $this->result;
    }

    /**
     * Get affected rows for ZTD results.
     *
     * @return int The number of affected rows from ZTD processing, or from the statement.
     */
    public function affectedRows(): int
    {
        if ($this->result !== null && !$this->result->isPassthrough()) {
            return $this->result->rowCount();
        }

        return (int) mysqli_stmt_affected_rows($this->statement);
    }

    /**
     * Execute the statement, applying ZTD simulation as needed.
     *
     * @template TParameter
     * @param array<TParameter>|null $params Optional parameters to bind (PHP 8.1+).
     * @throws ZtdMysqliException When the session cannot process the native result.
     */
    public function execute(?array $params = null): bool
    {
        $this->result = null;
        if ($this->plan !== null && !$this->executor->shouldExecute($this->plan)) {
            return false;
        }
        if ($this->plan !== null && $this->connection !== null) {
            LastInsertId::apply($this->connection);
        }
        if ($this->plan === null || !$this->executor->needsPostProcessing($this->plan)) {
            return mysqli_stmt_execute($this->statement, $params);
        }
        if (!mysqli_stmt_execute($this->statement, $params)) {
            return false;
        }
        $native = mysqli_stmt_get_result($this->statement);
        $this->result = (new MysqliResultProcessor())->process($this->executor, $this->plan, $native, mysqli_stmt_affected_rows($this->statement));
        if ($this->connection !== null) {
            LastInsertId::remember($this->connection, $this->executor->session()->generatedKey(), $this->executor->session()->lastInsertId());
        }
        if ($native instanceof mysqli_result) {
            $native->free();
        }
        return $this->result->isSuccess();
    }

    /**
     * Coordinate the native statement with its simulated result.
     */
    public function getResult(): mysqli_result|false
    {
        if ($this->result !== null && !$this->result->isPassthrough()) {
            if (!$this->result->hasResultSet()) {
                return false;
            }
        }

        return mysqli_stmt_get_result($this->statement);
    }

    /**
     * Coordinate the native statement with its simulated result.
     */
    public function fetch(): ?bool
    {
        if ($this->result !== null && !$this->result->isPassthrough()) {
            if (!$this->result->hasResultSet()) {
                return null;
            }
        }

        return mysqli_stmt_fetch($this->statement);
    }

    /**
     * Prepare a statement, as mysqli_stmt::prepare() does, with the SQL ZTD rewrites it to.
     *
     * @throws ZtdMysqliException When ZTD cannot rewrite the statement.
     */
    public function prepare(string $query): bool
    {
        $this->result = null;
        $this->plan = null;
        if (!$this->executor->session()->isEnabled()) {
            return mysqli_stmt_prepare($this->statement, $query);
        }
        try {
            $plan = $this->executor->rewrite($query);
        } catch (DatabaseException $e) {
            throw new ZtdMysqliException($e->getMessage(), 0, $e);
        }
        if (!mysqli_stmt_prepare($this->statement, $plan->sql())) {
            return false;
        }
        $this->plan = $plan;

        return true;
    }

    /**
     * Coordinate the native statement with its simulated result.
     */
    public function reset(): bool
    {
        $this->result = null;

        return mysqli_stmt_reset($this->statement);
    }
}
