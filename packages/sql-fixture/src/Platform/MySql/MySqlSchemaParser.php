<?php

declare(strict_types=1);

namespace SqlFixture\Platform\MySql;

use SqlFixture\Schema\SchemaParserInterface;
use SqlFixture\Schema\TableSchema;
use SqlFixture\Version\ServerVersion;
use SqlSemantics\AnalysisException;
use SqlSemantics\Platform\MySql\Semantics;
use SqlSemantics\StatementKind;

/**
 * Reads MySQL CREATE TABLE statements into table schemas.
 *
 * Statements are read with the grammar of the MySQL release given, the default release when none is.
 * A statement the release cannot parse, and one MySQL refuses because a column is defined twice or a
 * key names a column the table lacks, is rejected.
 */
final class MySqlSchemaParser implements SchemaParserInterface
{
    private readonly Semantics $semantics;

    /**
     * Selects the MySQL release whose grammar reads the statements.
     *
     * @throws \SqlFixture\Version\UnsupportedVersionException
     */
    public function __construct(?string $version = null)
    {
        $this->semantics = new Semantics(ServerVersion::resolve('mysql', $version)->tag);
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

        if (($statement->tree()->firstToken()->name ?? 'END_OF_INPUT') === 'END_OF_INPUT') {
            throw new \SqlFixture\Schema\Exception\InvalidSqlException($createTableSql, 'No statements found');
        }

        $table = $statement->declarations()[0] ?? null;
        if ($statement->kind() !== StatementKind::CreateTable || $table === null) {
            throw new \SqlFixture\Schema\Exception\ExpectedCreateTableException($createTableSql);
        }

        $tableName = (new Schema\TableDefinition())->extractTableName($table);
        $columns = (new Schema\TableDefinition())->extractColumns($statement, $table);
        $primaryKeys = (new Schema\TableDefinition())->extractPrimaryKeys($table);

        return new TableSchema($tableName, $columns, $primaryKeys);
    }
}
