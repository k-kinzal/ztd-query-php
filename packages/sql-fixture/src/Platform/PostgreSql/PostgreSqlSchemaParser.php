<?php

declare(strict_types=1);

namespace SqlFixture\Platform\PostgreSql;

use SqlFixture\Schema\SchemaParserInterface;
use SqlFixture\Schema\TableSchema;
use SqlFixture\Version\ServerVersion;
use SqlSemantics\AnalysisException;
use SqlSemantics\Platform\PostgreSql\Semantics;
use SqlSemantics\StatementKind;

/**
 * Reads PostgreSQL CREATE TABLE statements into table schemas.
 *
 * Statements are read with the grammar of the PostgreSQL release given, the default release when none is.
 * Names are folded as PostgreSQL folds them: an unquoted name is lowercased and a quoted one is kept as written.
 * A statement the release cannot parse, and one PostgreSQL refuses because a column is defined twice or a key
 * names a column the table lacks, is rejected.
 *
 * @visibility public
 * @example Read a table whose names PostgreSQL folds to lowercase
 *     $schema = (new \SqlFixture\Platform\PostgreSql\PostgreSqlSchemaParser())->parse('CREATE TABLE Users (ID serial PRIMARY KEY, Name varchar(30) NOT NULL)');
 *     $schema->tableName // => 'users'
 *     $schema->primaryKeys // => ['id']
 *     $schema->columns['name']->length // => 30
 */
final class PostgreSqlSchemaParser implements SchemaParserInterface
{
    private readonly Semantics $semantics;

    /**
     * Selects the PostgreSQL release whose grammar reads the statements.
     *
     * @throws \SqlFixture\Version\UnsupportedVersionException
     */
    public function __construct(?string $version = null)
    {
        $this->semantics = new Semantics(ServerVersion::resolve('pgsql', $version)->tag);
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

        if ($statement->tree()->firstToken() === null) {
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
