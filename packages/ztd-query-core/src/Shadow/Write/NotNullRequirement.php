<?php

declare(strict_types=1);

namespace ZtdQuery\Shadow\Write;

use ZtdQuery\Exception\NotNullViolationException;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Shadow\Mutation\RowConstraints;

/**
 * Refuses a row that holds NULL in a NOT NULL column.
 *
 * A NULL the statement gives a column is refused before one in a column that takes its own default, and the refusal
 * tells which of the two it is, as a database reports a column without a default apart from a NULL written to it.
 *
 * @example A NULL in a column that takes its own default is refused as left out
 *     (new \ZtdQuery\Shadow\Write\NotNullRequirement(new \ZtdQuery\Schema\TableDefinition(['id', 'name'], [], ['id'], ['name'], []), 'users', 'INSERT INTO users (id) VALUES (1)'))->refusal(\ZtdQuery\Shadow\Write\ProposedRow::omitting(['id' => 1, 'name' => null], ['name']))?->isOmitted() // => true
 */
final class NotNullRequirement implements RowRequirement
{
    private RowConstraints $constraints;

    /**
     * Binds the table the rows are written to and the statement that writes them.
     */
    public function __construct(?TableDefinition $definition, string $tableName, string $sql)
    {
        $this->constraints = new RowConstraints($definition, $tableName, $sql);
    }

    /**
     * Returns the refusal of a NULL in a NOT NULL column of the row, or null when the row holds none.
     */
    public function refusal(ProposedRow $row): ?NotNullViolationException
    {
        return $this->constraints->nullRefusal($row->values, $row->omittedColumns());
    }
}
