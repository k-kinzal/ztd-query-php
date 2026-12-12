<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Schema;

use SqlSemantics\Platform\MySql\Statement;
use SqlSemantics\StatementKind;
use ZtdQuery\Platform\MySql\Schema\Create\DeclaredTable;
use ZtdQuery\Platform\MySql\Schema\Partition\PartitionClause;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\SchemaParser;
use ZtdQuery\Schema\TableDefinition;

/**
 * Reads the definition of a table from its CREATE TABLE statement, as SQL Semantics declares it.
 *
 * @visibility public
 * @example Read a table definition
 *     $definition = (new \ZtdQuery\Platform\MySql\Schema\MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, email VARCHAR(255) NOT NULL UNIQUE)');
 *     $definition?->primaryKeys // => ['id']
 *     $definition?->uniqueConstraints // => ['email' => ['email']]
 */
final class MySqlSchemaParser implements SchemaParser
{
    private MySqlStatementAnalyzer $analyzer;

    /**
     * Reads statements with the given analyzer, or with a new one.
     */
    public function __construct(?MySqlStatementAnalyzer $analyzer = null)
    {
        $this->analyzer = $analyzer ?? new MySqlStatementAnalyzer();
    }

    /**
     * {@inheritDoc}
     */
    public function parse(string $createTableSql): ?TableDefinition
    {
        $statement = $this->analyzer->analyze($createTableSql);
        return $statement === null ? null : $this->fromStatement($statement);
    }

    /**
     * Returns the definition an analyzed CREATE TABLE declares, or null for any other statement.
     */
    public function fromStatement(Statement $statement): ?TableDefinition
    {
        if ($statement->kind() !== StatementKind::CreateTable) {
            return null;
        }
        $declaration = $statement->declarations()[0] ?? null;
        if ($declaration === null) {
            return null;
        }
        return (new DeclaredTable())->definition(
            $declaration,
            (new PartitionClause($this->analyzer->decoder()))->of($statement),
        );
    }
}
