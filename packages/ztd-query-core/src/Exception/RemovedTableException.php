<?php

declare(strict_types=1);

namespace ZtdQuery\Exception;

use Override;
use ZtdQuery\Exception\Database\DatabaseError;

/**
 * Refuses a statement naming a table the session has dropped.
 *
 * Once a session drops a table, the table is gone for that session, whatever
 * the physical database still holds under the name. A statement that reads or
 * writes it is refused the way the database refuses a table that does not
 * exist, so the refusal carries the database's own message, SQLSTATE and
 * error code, which the platform supplies. Unlike a table the session never
 * knew, it is refused whatever the unknown-schema policy says: letting it
 * through would read or write the physical table the session dropped.
 */
final class RemovedTableException extends SimulationException
{
    /**
     * @param string $sql The statement being refused, as written
     * @param string $tableName The dropped table the statement names
     * @param string $message What the database says about a table that does not exist
     * @param string $sqlState The SQLSTATE the database reports for it
     * @param int|null $driverErrorCode The error code the database reports for it, or null when it reports none
     */
    public function __construct(
        private readonly string $sql,
        private readonly string $tableName,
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
     * Answers the dropped table the statement names.
     *
     * @return string The table name, as the statement wrote it
     */
    public function getTableName(): string
    {
        return $this->tableName;
    }

    /**
     * Answers the SQLSTATE the database reports for a table that does not exist.
     *
     * @return string Five characters, such as `42S02`
     */
    public function getSqlState(): string
    {
        return $this->sqlState;
    }

    /**
     * Answers the error code the database reports for a table that does not exist.
     *
     * @return int|null The code, such as 1146, or null when the database reports none
     */
    public function getDriverErrorCode(): ?int
    {
        return $this->driverErrorCode;
    }

    /**
     * {@inheritDoc}
     *
     * @return DatabaseError The SQLSTATE, error code and message the platform supplied
     */
    #[Override]
    public function databaseError(): DatabaseError
    {
        return new DatabaseError($this->sqlState, $this->driverErrorCode, $this->getMessage());
    }
}
