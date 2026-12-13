<?php

declare(strict_types=1);

namespace ZtdQuery\Rewrite;

use ZtdQuery\Exception\SimulationException;
use ZtdQuery\Schema\CheckConstraint;

/**
 * Asks the database whether the session's rows of a table keep its CHECK constraints.
 *
 * A rewriter implements this when its dialect can evaluate the conditions a table declares. The conditions are
 * evaluated by the database itself, against the rows the session holds, so they mean what they mean to the database.
 */
interface CheckConstraintDialect
{
    /**
     * Returns a query, already rewritten against the session's rows, whose only row has one column: the key in
     * `$checks` of the constraint the database would report first, or NULL when every row keeps every constraint.
     *
     * @param string $tableName The table whose rows are checked
     * @param non-empty-array<int, CheckConstraint> $checks The enforced constraints of the table, by key
     *
     * @return string The query to run
     */
    public function checkQuery(string $tableName, array $checks): string;

    /**
     * Returns a query, already rewritten against the session's rows, whose only row holds the value of each column
     * named, written as the database writes it when it describes a row it refuses, or NULL; or null when the
     * database's refusal does not describe the row.
     *
     * @param string $tableName The table whose only row is described
     * @param list<string> $columns The columns of the table, in the order the database lists them
     *
     * @return string|null The query to run, or null when there is nothing to ask
     */
    public function failingRowQuery(string $tableName, array $columns): ?string;

    /**
     * Returns the refusal the database gives a statement that leaves a row breaking a constraint.
     *
     * @param string $sql The statement being refused
     * @param string $tableName The table whose constraint a row breaks
     * @param CheckConstraint $check The constraint the database reports
     * @param bool $altered Whether the statement changed what the table declares, rather than only its rows
     * @param list<string|null>|null $failingRow The row that breaks it, as failingRowQuery() wrote it, or null when it is not described
     *
     * @return SimulationException The refusal
     */
    public function checkViolation(string $sql, string $tableName, CheckConstraint $check, bool $altered, ?array $failingRow = null): SimulationException;
}
