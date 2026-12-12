<?php

declare(strict_types=1);

namespace ZtdQuery\Exception\Constraint;

use ZtdQuery\Exception\SimulationException;

/**
 * Refuses an upsert that would update a row the same statement already inserted or updated.
 *
 * PostgreSQL does not let one `INSERT ... ON CONFLICT DO UPDATE` touch a row
 * twice, because which of the proposed rows would win depends on the order it
 * happened to read them in. It refuses the whole statement instead, with
 * SQLSTATE 21000 (cardinality violation).
 */
final class RowAffectedTwiceException extends SimulationException
{
    /**
     * @param string $sql Statement being simulated
     * @param string $tableName Table being written to
     */
    public function __construct(private readonly string $sql, private readonly string $tableName)
    {
        parent::__construct('ON CONFLICT DO UPDATE command cannot affect row a second time');
    }

    /**
     * Answers the statement that was refused.
     *
     * @return string The statement
     */
    public function getSql(): string
    {
        return $this->sql;
    }

    /**
     * Answers the table the statement was writing to.
     *
     * @return string The table
     */
    public function getTableName(): string
    {
        return $this->tableName;
    }
}
