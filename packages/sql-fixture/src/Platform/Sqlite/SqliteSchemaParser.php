<?php

declare(strict_types=1);

namespace SqlFixture\Platform\Sqlite;

use SqlFixture\Schema\SchemaParserInterface;
use SqlFixture\Schema\TableSchema;
use SqlFixture\Version\ServerVersion;
use SqlSemantics\AnalysisException;
use SqlSemantics\Platform\Sqlite\Semantics;
use SqlSemantics\StatementKind;

/**
 * Reads SQLite CREATE TABLE statements into table schemas.
 *
 * Statements are read with the grammar of the SQLite release given, the default release when none is.
 * A statement the release cannot parse, and one SQLite refuses because a column is defined twice or a
 * key names a column the table lacks, is rejected.
 *
 * @visibility public
 * @example Read column dimensions and a composite primary key
 *     $schema = (new \SqlFixture\Platform\Sqlite\SqliteSchemaParser())->parse('CREATE TABLE users (tenant INT, id INT, name VARCHAR(30), PRIMARY KEY (tenant, id))');
 *     $schema->primaryKeys // => ['tenant', 'id']
 *     $schema->columns['name']->length // => 30
 */
final class SqliteSchemaParser implements SchemaParserInterface
{
    private readonly Semantics $semantics;

    /**
     * Selects the SQLite release whose grammar reads the statements.
     *
     * @throws \SqlFixture\Version\UnsupportedVersionException
     */
    public function __construct(?string $version = null)
    {
        $this->semantics = new Semantics(ServerVersion::resolve('sqlite', $version)->tag);
    }

    /**
     * Parses the supplied declaration into its normalized representation.
     * @throws \SqlFixture\Schema\Exception\InvalidSqlException
     * @throws \SqlFixture\Schema\Exception\ExpectedCreateTableException
     * @throws \SqlFixture\Schema\Exception\MissingColumnDefinitionsException
     */
    public function parse(string $createTableSql): TableSchema
    {
        try {
            $statement = $this->semantics->analyze($createTableSql);
        } catch (AnalysisException $e) {
            throw new \SqlFixture\Schema\Exception\InvalidSqlException($createTableSql, rtrim($e->getMessage(), '.'), $e);
        }

        if (($statement->tree()->firstToken()->name ?? 'SEMI') === 'SEMI') {
            throw new \SqlFixture\Schema\Exception\InvalidSqlException($createTableSql, 'No statements found');
        }

        $table = $statement->declarations()[0] ?? null;
        if ($statement->kind() !== StatementKind::CreateTable || $table === null) {
            throw new \SqlFixture\Schema\Exception\ExpectedCreateTableException($createTableSql);
        }

        $definition = new Schema\TableDefinition();

        return new TableSchema(
            $definition->extractTableName($table),
            $definition->extractColumns($statement, $table),
            $definition->extractPrimaryKeys($table),
        );
    }
}
