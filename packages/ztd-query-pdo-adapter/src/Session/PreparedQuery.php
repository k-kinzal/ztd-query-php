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
 * On MySQL, the columns of its result are described as the driver describes those of the tables they are read from.
 *
 * @visibility ZtdQuery\Adapter\Pdo
 */
final class PreparedQuery
{
    /**
     * @param Closure(string): (PDOStatement|false) $prepare Native preparation with its original options.
     * @param MySqlColumnMeta|null $columns Describes the result columns read from session tables, or null when the
     *     driver's description is reported as it is
     */
    public function __construct(
        private readonly QueryExecutor $executor,
        private readonly string $sql,
        private readonly Closure $prepare,
        private readonly ?MySqlColumnMeta $columns = null,
    ) {
    }

    /**
     * The metadata to report for a column of the statement's result, run with the plan, given what the driver
     * reports for it.
     *
     * @param array{name: string, table?: string, native_type?: string, len: int, flags: array<int, string>, precision: int<0, max>, pdo_type: 0|1|2|3|4|5|6|536870912|1073741824|2147483648} $meta What the driver reports for the column
     *
     * @return array{name: string, table?: string, native_type?: string, len: int, flags: array<int, string>, precision: int<0, max>, pdo_type: 0|1|2|3|4|5|6|536870912|1073741824|2147483648}
     */
    public function columnMeta(array $meta, ?RewritePlan $plan, int $column, int $columnCount): array
    {
        return $this->columns?->describe($meta, $plan, $column, $columnCount) ?? $meta;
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
