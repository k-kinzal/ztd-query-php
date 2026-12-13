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
     * Returns the refusal the database gives a statement that leaves a row breaking a constraint.
     *
     * @param string $sql The statement being refused
     * @param string $tableName The table whose constraint a row breaks
     * @param CheckConstraint $check The constraint the database reports
     * @param bool $altered Whether the statement changed what the table declares, rather than only its rows
     *
     * @return SimulationException The refusal
     */
    public function checkViolation(string $sql, string $tableName, CheckConstraint $check, bool $altered): SimulationException;
}
