<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Shadow\Write;

use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\Write\NotNullRequirement;
use ZtdQuery\Shadow\Write\WritePolicy;

/**
 * The rules MySQL decides the rows an INSERT, REPLACE or INSERT ... ON DUPLICATE KEY UPDATE writes by.
 *
 * A row that still holds NULL in a NOT NULL column, after the result select writes the implicit defaults
 * {@see ImplicitDefaults} says MySQL writes, is refused; with IGNORE no such row is left. The rows are counted as
 * {@see MySqlRowCounting} says MySQL counts them.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class MySqlWritePolicy
{
    /**
     * Binds the table definitions, to find the foreign keys that reference a table.
     */
    public function __construct(private TableDefinitionRegistry $registry)
    {
    }

    /**
     * Returns the policy of a write to a table, or null when the table's definition is not known.
     */
    public function of(string $tableName, ?TableDefinition $definition, string $sql, bool $ignore): ?WritePolicy
    {
        if ($definition === null) {
            return null;
        }
        $requirements = $ignore ? [] : [new NotNullRequirement($definition, $tableName, $sql)];

        return new WritePolicy($requirements, new MySqlRowCounting($definition, $this->referenced($tableName)));
    }

    /**
     * Answers whether a foreign key of a table the session knows, the table itself included, references the table.
     */
    public function referenced(string $tableName): bool
    {
        foreach ($this->registry->getAll() as $definition) {
            foreach ($definition->foreignKeys as $foreignKey) {
                if (strcasecmp($foreignKey->referencedTable, $tableName) === 0) {
                    return true;
                }
            }
        }

        return false;
    }
}
