<?php

declare(strict_types=1);

namespace ZtdQuery\Exception\Constraint;

use Override;
use ZtdQuery\Exception\Database\DatabaseError;
use ZtdQuery\Exception\SimulationException;

/**
 * Refuses a statement that leaves a row breaking a CHECK constraint of its table.
 *
 * The database refuses such a statement whole, and each database words the refusal its own way, so the refusal
 * carries the database's own message, SQLSTATE and error code, which the platform supplies.
 */
final class CheckViolationException extends SimulationException
{
    /**
     * @param string $sql The statement being refused, as written
     * @param string $tableName The table whose constraint a row breaks
     * @param string $constraint The name or condition the database reports the constraint by
     * @param string $message What the database says about the row
     * @param string $sqlState The SQLSTATE the database reports for it
     * @param int|null $driverErrorCode The error code the database reports for it, or null when it reports none
     */
    public function __construct(
        private readonly string $sql,
        private readonly string $tableName,
        private readonly string $constraint,
        string $message,
        private readonly string $sqlState,
        private readonly ?int $driverErrorCode = null,
    ) {
        parent::__construct($message);
    }

    /**
     * Answers the statement being refused.
     *
     * @return string The statement, as written
     */
    public function getSql(): string
    {
        return $this->sql;
    }

    /**
     * Answers the table whose constraint a row breaks.
     *
     * @return string The table name
     */
    public function getTableName(): string
    {
        return $this->tableName;
    }

    /**
     * Answers the constraint a row breaks.
     *
     * @return string Its name, or its condition when the database reports the condition
     */
    public function getConstraint(): string
    {
        return $this->constraint;
    }

    /**
     * Answers the SQLSTATE the database reports for a row breaking a CHECK constraint.
     *
     * @return string Five characters, such as `23514`
     */
    public function getSqlState(): string
    {
        return $this->sqlState;
    }

    /**
     * Answers the error code the database reports for a row breaking a CHECK constraint.
     *
     * @return int|null The code, such as 3819, or null when the database reports none
     */
    public function getDriverErrorCode(): ?int
    {
        return $this->driverErrorCode;
    }

    /**
     * {@inheritDoc}
     *
     * A message the platform wrote with a `DETAIL` line, as PostgreSQL describes the failing row, carries the
     * line as the detail.
     *
     * @return DatabaseError The SQLSTATE, error code and message the platform supplied
     */
    #[Override]
    public function databaseError(): DatabaseError
    {
        $parts = explode("\nDETAIL:  ", $this->getMessage(), 2);

        return new DatabaseError($this->sqlState, $this->driverErrorCode, $parts[0], $parts[1] ?? null);
    }
}
