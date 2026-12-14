<?php

declare(strict_types=1);

namespace ZtdQuery\Exception;

/**
 * Exception thrown when a NOT NULL constraint is violated.
 *
 * The row is carried as the table would store it, because some databases
 * quote the whole row in their refusal.
 *
 * @template TValue = mixed
 * @phpstan-type StoredRow array<string, TValue>
 */
final class NotNullViolationException extends SimulationException
{
    /**
     * The SQL statement that caused the violation.
     */
    private string $sql;

    /**
     * The name of the table.
     */
    private string $tableName;

    /**
     * The name of the column that cannot be NULL.
     */
    private string $columnName;

    /**
     * @param string $sql The SQL statement.
     * @param string $tableName The name of the table.
     * @param string $columnName The name of the column that cannot be NULL.
     * @param StoredRow $row The row holding the NULL, by column, or empty when it is not known
     * @param bool $altered Whether the statement changed what the table declares, so that a row it already held
     *     breaks the constraint, rather than writing a row that breaks it
     * @param bool $omitted Whether the statement left the column out, or wrote DEFAULT, and the column has no
     *     default, rather than writing NULL to it
     */
    public function __construct(string $sql, string $tableName, string $columnName, private readonly array $row = [], private readonly bool $altered = false, private readonly bool $omitted = false)
    {
        parent::__construct(sprintf("Column '%s' in table '%s' cannot be NULL.", $columnName, $tableName));
        $this->sql = $sql;
        $this->tableName = $tableName;
        $this->columnName = $columnName;
    }

    /**
     * Get the SQL statement.
     */
    public function getSql(): string
    {
        return $this->sql;
    }

    /**
     * Get the name of the table.
     */
    public function getTableName(): string
    {
        return $this->tableName;
    }

    /**
     * Get the name of the column that cannot be NULL.
     */
    public function getColumnName(): string
    {
        return $this->columnName;
    }

    /**
     * Answers the row holding the NULL.
     *
     * @return StoredRow The row by column, or empty when it is not known
     */
    public function getRow(): array
    {
        return $this->row;
    }

    /**
     * Answers whether the statement changed what the table declares, rather than writing a row.
     *
     * @return bool True when a row the table already held breaks the constraint the statement declared
     */
    public function isAltered(): bool
    {
        return $this->altered;
    }

    /**
     * Whether the statement left the column out, or wrote DEFAULT, and the column has no default, rather than
     * writing NULL to it; some databases refuse that with another error.
     */
    public function isOmitted(): bool
    {
        return $this->omitted;
    }
}
