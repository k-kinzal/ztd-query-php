<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Shadow\Resolution;

use SqlSemantics\Schema\IndexDeclaration;
use SqlSemantics\Schema\SchemaEffect;
use ZtdQuery\Exception\Database\DatabaseError;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\ColumnNames;
use ZtdQuery\Schema\Key\TableIndex;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\Mutation\ShadowMutation;
use ZtdQuery\Shadow\Mutation\Table\CreateIndexMutation;
use ZtdQuery\Shadow\Mutation\Table\DropIndexMutation;
use ZtdQuery\Shadow\Mutation\Table\UnchangedSchemaMutation;

/**
 * Resolves `CREATE INDEX` and `DROP INDEX`, checking what SQLite checks in the order SQLite checks it.
 *
 * `CREATE [UNIQUE] INDEX [IF NOT EXISTS] name ON table (column [ASC | DESC], ...)` is simulated. SQLite checks, in
 * this order (https://www.sqlite.org/lang_createindex.html):
 *
 * 1. The table exists: `no such table: main.<table>`, with or without IF NOT EXISTS.
 * 2. No index has the name: `index <name> already exists`, or nothing with IF NOT EXISTS.
 * 3. No table or view has the name: `there is already a table named <name>`, with or without IF NOT EXISTS.
 * 4. The name does not start with `sqlite_`: `object name reserved for internal use: <name>`.
 * 5. The table is not a view or a virtual table: `views may not be indexed`, `virtual tables may not be indexed`.
 *    A view counts as a table for the first check.
 * 6. Every indexed column exists: `no such column: <column>`.
 * 7. For a unique index, no two rows repeat each other in its columns: `UNIQUE constraint failed: ...`.
 *
 * An index over an expression, with a COLLATE clause, or with a WHERE clause (a partial index) is refused as not
 * simulated: which rows it orders or refuses depends on SQLite's evaluation of the expression, the collation or the
 * predicate. So is a schema-qualified index name, because ZTD keeps one namespace of names for the main and temp
 * schemas, where SQLite keeps one per schema.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class IndexMutationResolver
{
    /**
     * Binds the virtual schema and the views the session knows.
     */
    public function __construct(
        private TableDefinitionRegistry $registry,
        private ViewDefinitionSet $views = new ViewDefinitionSet(),
    ) {
    }

    /**
     * Resolves CREATE INDEX; IF NOT EXISTS of an index that exists changes nothing.
     *
     * @throws InvalidStatementException When SQLite refuses the statement
     * @throws UnsupportedSqlException When the index is of a form ZTD does not simulate
     */
    public function resolveCreateIndex(SchemaEffect $effect, string $sql): ShadowMutation
    {
        $declaration = $effect->index;
        if ($declaration === null || $declaration->name->schema !== null || $declaration->table->schema !== null) {
            throw UnsupportedSqlException::notSimulated($sql, 'CREATE INDEX with a schema-qualified name');
        }
        $lookup = new MutationTableLookup($this->registry);
        $tableName = $lookup->tableName($declaration->table->name);
        $definition = $this->registry->get($tableName);
        if ($definition === null && !$this->namesTableOrView($declaration->table->name)) {
            throw self::refusal($sql, 'unknown_table', 'no such table: main.' . $declaration->table->name);
        }
        $name = $declaration->name->name;
        if ((new IndexNames($this->registry))->owner($name) !== null) {
            if ($effect->conditional) {
                return new UnchangedSchemaMutation($tableName);
            }
            throw self::refusal($sql, 'duplicate_index', "index {$name} already exists");
        }
        if ($this->namesTableOrView($name)) {
            throw self::refusal($sql, 'duplicate_name', "there is already a table named {$name}");
        }
        if (stripos($name, 'sqlite_') === 0) {
            throw self::refusal($sql, 'reserved_name', "object name reserved for internal use: {$name}");
        }
        if ($definition === null) {
            throw self::refusal($sql, 'view', 'views may not be indexed');
        }
        if ($definition->virtual) {
            throw self::refusal($sql, 'virtual_table', 'virtual tables may not be indexed');
        }

        return new CreateIndexMutation($tableName, $this->index($declaration, $definition, $sql), $this->registry, $sql);
    }

    /**
     * Resolves DROP INDEX; IF EXISTS of an index that does not exist changes nothing.
     *
     * @throws InvalidStatementException When no index has the name
     * @throws UnsupportedSqlException When the name is schema-qualified
     */
    public function resolveDropIndex(SchemaEffect $effect, string $sql): ShadowMutation
    {
        if ($effect->target->schema !== null) {
            throw UnsupportedSqlException::notSimulated($sql, 'DROP INDEX with a schema-qualified name');
        }
        $name = $effect->target->name;
        $owner = (new IndexNames($this->registry))->owner($name);
        if ($owner === null) {
            if ($effect->conditional) {
                return new UnchangedSchemaMutation($name);
            }
            throw self::refusal($sql, 'unknown_index', "no such index: {$name}");
        }

        return new DropIndexMutation($owner, $name, $this->registry, $sql);
    }

    /**
     * Returns the index a declaration creates, its columns spelled as the table declares them.
     *
     * @throws InvalidStatementException When a column the index names does not exist
     * @throws UnsupportedSqlException When the index is over an expression, has a COLLATE clause or a WHERE clause
     */
    public function index(IndexDeclaration $declaration, TableDefinition $definition, string $sql): TableIndex
    {
        $columns = [];
        foreach ($declaration->columns as $entry) {
            $column = ColumnNames::declared($definition, $entry);
            if ($column !== null) {
                $columns[] = $column;
                continue;
            }
            if (preg_match('/\A[A-Za-z_][A-Za-z0-9_$]*\z/', $entry) === 1) {
                throw self::refusal($sql, 'unknown_column', "no such column: {$entry}");
            }
            throw UnsupportedSqlException::notSimulated($sql, 'CREATE INDEX over an expression or with COLLATE');
        }
        if ($columns === [] || $declaration->whereExpression !== null) {
            throw UnsupportedSqlException::notSimulated($sql, 'CREATE INDEX with a WHERE clause');
        }

        return new TableIndex($declaration->name->name, $columns, $declaration->unique);
    }

    /**
     * Answers whether a table or a view the session knows has a name, compared as SQLite compares names.
     */
    public function namesTableOrView(string $name): bool
    {
        foreach (array_keys($this->registry->getAll()) as $table) {
            if (strcasecmp($table, $name) === 0) {
                return true;
            }
        }
        foreach (array_keys($this->views->orderedDefinitions()) as $view) {
            if (strcasecmp($view, $name) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the refusal SQLite reports for a statement it does not run, with SQLite's message.
     */
    public static function refusal(string $sql, string $reason, string $message): InvalidStatementException
    {
        return new InvalidStatementException($sql, $reason, $message, new DatabaseError('HY000', 1, $message));
    }
}
