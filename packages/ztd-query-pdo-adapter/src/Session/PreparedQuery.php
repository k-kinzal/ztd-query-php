<?php

declare(strict_types=1);

namespace ZtdQuery\Adapter\Pdo\Session;

use Closure;
use PDOStatement;
use ZtdQuery\Connection\Exception\DatabaseException;
use ZtdQuery\QueryExecutor;
use ZtdQuery\Rewrite\RewritePlan;

/**
 * Rewrites a prepared query against the current shadow before each execution.
 * The native preparation callback retains the caller's driver options.
 *
 * @visibility ZtdQuery\Adapter\Pdo
 */
final class PreparedQuery
{
    /**
     * @param Closure(string): (PDOStatement|false) $prepare Native preparation with its original options.
     */
    public function __construct(
        private readonly QueryExecutor $executor,
        private readonly string $sql,
        private readonly Closure $prepare,
    ) {
    }

    /**
     * Resolve a fresh plan after any preceding shadow mutations.
     *
     * @throws DatabaseException When the session rejects the query.
     */
    public function rewrite(): RewritePlan
    {
        return $this->executor->rewrite($this->sql);
    }

    /**
     * Answers the statement, as the application wrote it.
     */
    public function sql(): string
    {
        return $this->sql;
    }

    /**
     * Prepare the rewritten SQL using the caller's original driver options.
     *
     * @return PDOStatement|false The statement, or false when the driver will not prepare it, which leaves the
     *     driver's error on the connection
     */
    public function prepare(string $sql): PDOStatement|false
    {
        return ($this->prepare)($sql);
    }
}
