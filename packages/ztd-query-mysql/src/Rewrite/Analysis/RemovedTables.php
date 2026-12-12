<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Rewrite\Analysis;

use SqlSemantics\Binding\TableReference;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Platform\MySql\Statement;
use ZtdQuery\Exception\RemovedTableException;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\ShadowStore;

/**
 * Refuses a statement naming a table the session dropped, as MySQL refuses a table that does not exist.
 *
 * After `DROP TABLE` the session holds no table of the name, so the statement would otherwise be passed to MySQL,
 * which reads or writes the physical table the session dropped. MySQL says `Table '<database>.<table>' doesn't
 * exist` (SQLSTATE 42S02, error 1146) for a table of the current database or of a named one, and `No database
 * selected` (SQLSTATE 3D000, error 1046) when the name has no database and there is no current one.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class RemovedTables
{
    /**
     * Binds the session state that says which tables were dropped and which are held again.
     *
     * @param string|null $database The current database, or null when there is none
     */
    public function __construct(
        private TableDefinitionRegistry $registry,
        private ShadowStore $shadowStore,
        private ViewDefinitionSet $views,
        private ?string $database,
    ) {
    }

    /**
     * Refuses the statement at the first table it names that the session dropped and holds no longer.
     *
     * A name a common table expression or a derived table answers to is not a table, and a table of a database
     * other than the current one is not the session's; without a current database, the session's tables answer to
     * every database, as {@see SessionCatalog::databasesOf()} reads them.
     *
     * @throws RemovedTableException When the statement names a dropped table.
     */
    public function assertNoneNamed(Statement $statement, string $sql): void
    {
        foreach ($statement->tableReferences() as $reference) {
            if ($this->names($reference)) {
                throw $this->refusal($sql, $reference->name->name, $reference->name->schema);
            }
        }
    }

    /**
     * Answers whether a table reference names a table the session dropped and holds no longer.
     */
    public function names(TableReference $reference): bool
    {
        if ($reference->resolution !== TableResolutionKind::Missing && $reference->resolution !== TableResolutionKind::Undeclared) {
            return false;
        }
        $schema = $reference->name->schema;
        if ($schema !== null && $this->database !== null && strcasecmp($schema, $this->database) !== 0) {
            return false;
        }
        $name = $reference->name->name;
        foreach (array_keys($this->registry->getAllRemoved()) as $removed) {
            if (strcasecmp($removed, $name) === 0) {
                return !$this->registry->has($removed) && !$this->shadowStore->has($removed) && !$this->views->has($removed);
            }
        }

        return false;
    }

    /**
     * Returns MySQL's refusal of a table that does not exist.
     */
    public function refusal(string $sql, string $table, ?string $schema = null): RemovedTableException
    {
        $database = $schema ?? $this->database;
        if ($database === null) {
            return new RemovedTableException($sql, $table, 'No database selected', '3D000', 1046);
        }

        return new RemovedTableException($sql, $table, sprintf("Table '%s.%s' doesn't exist", $database, $table), '42S02', 1146);
    }
}
