<?php

declare(strict_types=1);

namespace ZtdQuery\Exception;

/**
 * Exception thrown when a FOREIGN KEY constraint is violated.
 *
 * @template TValue = mixed
 * @phpstan-type KeyValues list<TValue>
 */
final class ForeignKeyViolationException extends SimulationException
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
     * The name of the foreign key constraint.
     */
    private string $constraintName;

    /**
     * The name of the referenced table.
     */
    private string $referencedTable;

    /**
     * The name of the referenced column.
     */
    private string $referencedColumn;

    /**
     * Reports a constraint a statement left broken, or was forbidden by.
     *
     * A key may point at several columns; the message names the first, which
     * is what a database says too.
     *
     * @param string $sql Statement being simulated
     * @param string $tableName Table holding the key
     * @param string $constraintName Constraint that was not honoured
     * @param string $referencedTable Table the key points at
     * @param list<string> $referencedColumns Columns it points at
     * @param KeyValues $values Values of the key in the child row, or empty when they are not known
     * @param bool $stillReferenced Whether a referenced row the statement deleted or changed is still pointed at,
     *     rather than a child row pointing at no row
     *
     * @return self Exception naming the constraint and what it points at
     */
    public static function of(
        string $sql,
        string $tableName,
        string $constraintName,
        string $referencedTable,
        array $referencedColumns,
        array $values = [],
        bool $stillReferenced = false,
    ): self {
        return new self(
            $sql,
            $tableName,
            $constraintName,
            $referencedTable,
            $referencedColumns[0] ?? '',
            $values,
            $stillReferenced,
        );
    }

    /**
     * @param string $sql The SQL statement.
     * @param string $tableName The name of the table.
     * @param string $constraintName The name of the foreign key constraint.
     * @param string $referencedTable The name of the referenced table.
     * @param string $referencedColumn The name of the referenced column.
     * @param KeyValues $values Values of the key in the child row, or empty when they are not known
     * @param bool $stillReferenced Whether a referenced row the statement deleted or changed is still pointed at
     */
    public function __construct(
        string $sql,
        string $tableName,
        string $constraintName,
        string $referencedTable,
        string $referencedColumn,
        private readonly array $values = [],
        private readonly bool $stillReferenced = false,
    ) {
        parent::__construct(sprintf(
            "Foreign key constraint '%s' violated: referenced row not found in '%s.%s'.",
            $constraintName,
            $referencedTable,
            $referencedColumn
        ));
        $this->sql = $sql;
        $this->tableName = $tableName;
        $this->constraintName = $constraintName;
        $this->referencedTable = $referencedTable;
        $this->referencedColumn = $referencedColumn;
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
     * Get the name of the foreign key constraint.
     */
    public function getConstraintName(): string
    {
        return $this->constraintName;
    }

    /**
     * Get the name of the referenced table.
     */
    public function getReferencedTable(): string
    {
        return $this->referencedTable;
    }

    /**
     * Get the name of the referenced column.
     */
    public function getReferencedColumn(): string
    {
        return $this->referencedColumn;
    }

    /**
     * Answers the values of the key in the child row.
     *
     * @return KeyValues The values, in the order of the key's columns, or empty when they are not known
     */
    public function getValues(): array
    {
        return $this->values;
    }

    /**
     * Answers whether the statement deleted or changed a referenced row that a child row still points at.
     *
     * @return bool True for a referenced row that is still pointed at, false for a child row pointing at no row
     */
    public function isStillReferenced(): bool
    {
        return $this->stillReferenced;
    }
}
