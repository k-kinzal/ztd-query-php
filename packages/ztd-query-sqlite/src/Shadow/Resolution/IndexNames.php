<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Shadow\Resolution;

use ZtdQuery\Schema\TableDefinitionRegistry;

/**
 * Finds the table that holds an index of a name, comparing names as SQLite does: ASCII letters in any case.
 *
 * SQLite keeps the names of tables, views and indexes of a schema in one namespace, so a statement that names a
 * table must also not take the name of an index.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class IndexNames
{
    /**
     * Binds the virtual schema.
     */
    public function __construct(
        private TableDefinitionRegistry $registry,
    ) {
    }

    /**
     * Returns the table that holds an index of the name, or null when no table does.
     */
    public function owner(string $indexName): ?string
    {
        foreach ($this->registry->getAll() as $tableName => $definition) {
            if ($definition->index($indexName) !== null) {
                return $tableName;
            }
        }

        return null;
    }
}
