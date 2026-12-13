<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Rewrite\Analysis;

use SqlSemantics\Platform\MySql\Statement;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\MySql\Rewrite\MySqlQueryGuard;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaParser;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaReflector;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\ShadowStore;

/**
 * The current database of the session, which the session's tables belong to.
 *
 * MySQL names a table within a database: `contacts` in `a` and `contacts` in `b` are two tables, and an unqualified
 * name is the table of the current database. The session keeps the tables of each database apart in the same way:
 * the shadow rows, the table definitions and the views of a database are a namespace of the session's state, and
 * the namespace read and written is the current database's. Tables of the database that was current when the
 * session began are in the null namespace, where a session that was handed its state keeps it.
 *
 * The current database changes on the server: by `USE`, and by the client switching it outside SQL
 * (`mysqli::select_db()`, `mysqli::change_user()`). After either, the session asks the server for its current
 * database before it reads the next statement, so a switch that failed changes nothing. The physical tables and
 * views of a database are read the first time the session holds nothing of it.
 *
 * A statement reads and writes the tables of the current database. One that names a table of another database the
 * session holds, such as `a.contacts` after switching from `a` to `b`, is refused rather than read from the physical
 * table, which does not hold the session's rows; so is one that creates a table in another database.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class SessionDatabase
{
    private bool $changed = false;

    private ?string $initial;

    /**
     * Binds the session state the current database selects, and the reflector that reads the server's.
     *
     * Without a reflector the current database never changes.
     */
    public function __construct(
        private MySqlStatementAnalyzer $analyzer,
        private ShadowStore $store,
        private TableDefinitionRegistry $registry,
        private ViewDefinitionSet $views,
        private ?MySqlSchemaReflector $reflector = null,
    ) {
        $this->initial = $analyzer->database();
    }

    /**
     * Records that the server's current database may have changed.
     */
    public function changed(): void
    {
        $this->changed = true;
    }

    /**
     * Records that the server's current database may have changed when a statement run as written is `USE`.
     */
    public function ranAsWritten(Statement $statement): void
    {
        if ((new MySqlQueryGuard($this->analyzer))->switchesDatabase($statement)) {
            $this->changed = true;
        }
    }

    /**
     * Answers whether the server's current database may have changed since the last statement was read.
     */
    public function pending(): bool
    {
        return $this->changed;
    }

    /**
     * Follows the server's current database, when it may have changed since the last statement.
     */
    public function follow(): void
    {
        if (!$this->changed || $this->reflector === null) {
            return;
        }
        $this->changed = false;
        $database = $this->reflector->currentDatabase();
        if ($database !== $this->analyzer->database()) {
            $this->use($database);
        }
    }

    /**
     * Makes a database the current one, reading its physical tables and views when the session holds nothing of
     * it.
     */
    public function use(?string $database): void
    {
        $this->analyzer->useDatabase($database);
        $namespace = $database === $this->initial ? null : $database;
        $this->store->useNamespace($namespace);
        $this->registry->useNamespace($namespace);
        $this->views->useNamespace($namespace);
        if ($database === null || $this->reflector === null || $this->registry->hasAnyTables() || $this->registry->getAllRemoved() !== [] || $this->views->hasAnyViews()) {
            return;
        }
        $parser = new MySqlSchemaParser($this->analyzer);
        foreach ($this->reflector->reflectAll() as $table => $createSql) {
            $definition = $parser->parse($createSql);
            if ($definition !== null) {
                $this->registry->register($table, $definition);
            }
        }
        foreach ($this->reflector->reflectViews() as $view => $definition) {
            $this->views->register($view, $definition);
        }
    }

    /**
     * Refuses a statement that names a table of a database other than the current one, when the session holds a
     * table of that name in that database, or that creates a table in another database.
     *
     * @throws UnsupportedSqlException When the statement names such a table.
     */
    public function assertNoTableOfAnotherDatabase(Statement $statement, string $sql): void
    {
        $current = $this->analyzer->database();
        if ($current === null) {
            return;
        }
        foreach ($statement->declarations() as $declaration) {
            $database = $declaration->name->schema;
            if ($database !== null && $database !== $current) {
                throw new UnsupportedSqlException($sql, sprintf('Table %s.%s of a database other than the current one', $database, $declaration->name->name));
            }
        }
        foreach ($statement->tableReferences() as $reference) {
            $database = $reference->name->schema;
            if ($database === null || $database === $current) {
                continue;
            }
            $namespace = $database === $this->initial ? null : $database;
            $name = strtolower($reference->name->name);
            if (isset(array_change_key_case($this->registry->getAllIn($namespace))[$name]) || isset(array_change_key_case($this->store->getAllIn($namespace))[$name])) {
                throw new UnsupportedSqlException($sql, sprintf('Table %s.%s of a database other than the current one', $database, $reference->name->name));
            }
        }
    }
}
