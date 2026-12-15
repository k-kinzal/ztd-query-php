<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Shadow\Resolution;

use ZtdQuery\Exception\UnknownSchemaException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;

/**
 * Checks shadow table lifecycle and resolves required schema definitions.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class MutationTableLookup
{
    /**
     * Binds the collaborators used by this operation.
     */
    public function __construct(
        private TableDefinitionRegistry $registry
    ) {
    }

    /**
     * Returns the name the session holds a table under, comparing names as SQLite does; the name itself when it holds none.
     *
     * @param list<string> $shadowTables Names of the tables the shadow holds rows for
     */
    public function tableName(string $name, array $shadowTables = []): string
    {
        foreach ([...array_keys($this->registry->getAll()), ...array_keys($this->registry->getAllRemoved()), ...$shadowTables] as $held) {
            if (strcasecmp($held, $name) === 0) {
                return $held;
            }
        }

        return $name;
    }

    /**
     * Checks shadow table lifecycle and resolves required schema definitions.
     * @throws UnknownSchemaException
     */
    public function definition(string $sql, string $tableName): TableDefinition
    {
        $definition = $this->registry->get($tableName);
        if ($definition === null) {
            throw new UnknownSchemaException($sql, $tableName, 'table');
        }

        return $definition;
    }

    /**
     * Refuses a write to a table that holds a unique index ZTD cannot model, read from the database: which rows the
     * index refuses is not known, so neither is what the write comes to.
     *
     * @throws UnsupportedSqlException
     */
    public function assertKeysAreKnown(string $sql, ?TableDefinition $definition): void
    {
        if ($definition !== null && $definition->hasOpaqueUniqueIndex()) {
            throw UnsupportedSqlException::notSimulated($sql, 'Write to a table with a unique index over an expression, with COLLATE or with WHERE');
        }
    }

    /**
     * Checks shadow table lifecycle and resolves required schema definitions.
     * @throws UnsupportedSqlException
     */
    public function assertTableWasNotRemoved(string $sql, string $tableName): void
    {
        if ($this->registry->isRemoved($tableName)) {
            throw new UnsupportedSqlException($sql, 'Table was removed from the virtual schema');
        }
    }
}
