<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Shadow\Write;

use ZtdQuery\Exception\NotNullViolationException;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Shadow\Write\ProposedRow;
use ZtdQuery\Shadow\Write\RowRequirement;
use ZtdQuery\Shadow\Write\ValueSource;

/**
 * Refuses a row that still holds NULL in a NOT NULL column after MySQL writes the implicit defaults
 * {@see ImplicitDefaults} says it writes.
 *
 * MySQL reports a NULL the statement gives a column ("Column cannot be null") before a column the statement leaves to
 * a default it does not have ("Field doesn't have a default value"), each in the order the table declares its
 * columns.
 *
 * @visibility ZtdQuery\Platform\MySql
 *
 * @example A NULL in a column the statement leaves out is refused as left out
 *     (new \ZtdQuery\Platform\MySql\Shadow\Write\MySqlNotNullRequirement(new \ZtdQuery\Schema\TableDefinition(['id', 'name'], [], ['id'], ['name'], []), 'users', 'INSERT INTO users (id) VALUES (1)'))->refusal(\ZtdQuery\Shadow\Write\ProposedRow::omitting(['id' => 1, 'name' => null], ['name']))?->isOmitted() // => true
 */
final class MySqlNotNullRequirement implements RowRequirement
{
    /**
     * Binds the table the rows are written to and the statement that writes them.
     */
    public function __construct(
        private readonly TableDefinition $definition,
        private readonly string $tableName,
        private readonly string $sql,
    ) {
    }

    /**
     * Returns the refusal of the first NULL the statement gives a NOT NULL column, else of the first NOT NULL column it
     * leaves to a default the column does not have, or null when the row holds no NULL in a NOT NULL column.
     *
     * @example
     *     (new \ZtdQuery\Platform\MySql\Shadow\Write\MySqlNotNullRequirement(new \ZtdQuery\Schema\TableDefinition(['id', 'a', 'b'], [], ['id'], ['a', 'b'], []), 't', 'SQL'))->refusal(\ZtdQuery\Shadow\Write\ProposedRow::omitting(['id' => 1, 'a' => null, 'b' => null], ['a']))?->getColumnName() // => 'b'
     */
    public function refusal(ProposedRow $row): ?NotNullViolationException
    {
        foreach ([ValueSource::Given, ValueSource::Omitted] as $source) {
            foreach ($this->definition->notNullColumns as $column) {
                if (array_key_exists($column, $row->values) && $row->values[$column] === null && $row->source($column) === $source) {
                    return new NotNullViolationException($this->sql, $this->tableName, $column, $row->values, omitted: $source === ValueSource::Omitted);
                }
            }
        }

        return null;
    }
}
