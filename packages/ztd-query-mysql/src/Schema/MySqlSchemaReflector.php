<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Schema;

use ZtdQuery\Connection\ConnectionInterface;
use ZtdQuery\Platform\MySql\Schema\View\MySqlViewDefinitionParser;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\SchemaReflector;
use ZtdQuery\Platform\ViewReflector;

/**
 * Fetches MySQL schema information via SQL queries.
 */
final class MySqlSchemaReflector implements SchemaReflector, ViewReflector
{
    /**
     * Connection instance used to issue schema queries.
     */
    private ConnectionInterface $connection;

    /**
     * Configure the dependencies used by this operation.
     */
    public function __construct(ConnectionInterface $connection, private ?MySqlStatementAnalyzer $analyzer = null)
    {
        $this->connection = $connection;
    }

    /**
     * {@inheritDoc}
     */
    public function getCreateStatement(string $tableName): ?string
    {
        $stmt = $this->connection->query("SHOW CREATE TABLE `$tableName`");
        if ($stmt === false) {
            return null;
        }

        $rows = $stmt->fetchAll();
        if ($rows === [] || !isset($rows[0]['Create Table']) || !is_string($rows[0]['Create Table'])) {
            return null;
        }

        return $rows[0]['Create Table'];
    }

    /**
     * {@inheritDoc}
     */
    public function reflectAll(): array
    {
        $stmt = $this->connection->query('SHOW TABLES');
        if ($stmt === false) {
            return [];
        }

        $tables = $stmt->fetchAll();
        $result = [];

        foreach ($tables as $row) {
            $values = array_values($row);
            $tableName = $values[0] ?? null;
            if (!is_string($tableName) || $tableName === '') {
                continue;
            }

            $createSql = $this->getCreateStatement($tableName);
            if ($createSql !== null) {
                $result[$tableName] = $createSql;
            }
        }

        return $result;
    }

    /**
     * Returns the session's current database, or null when none is selected or it could not be read.
     */
    public function currentDatabase(): ?string
    {
        $statement = $this->connection->query('SELECT DATABASE() AS ztd_database');
        $database = $statement === false ? null : ($statement->fetchAll()[0]['ztd_database'] ?? null);

        return is_string($database) && $database !== '' ? $database : null;
    }

    /**
     * {@inheritDoc}
     */
    public function reflectViews(): array
    {
        $stmt = $this->connection->query("SHOW FULL TABLES WHERE Table_type = 'VIEW'");
        if ($stmt === false) {
            return [];
        }

        $definitions = [];
        foreach ($stmt->fetchAll() as $row) {
            $viewName = array_values($row)[0] ?? null;
            if (!is_string($viewName) || $viewName === '') {
                continue;
            }
            $createStatement = $this->connection->query(
                'SHOW CREATE VIEW `' . str_replace('`', '``', $viewName) . '`',
            );
            if ($createStatement === false) {
                continue;
            }
            $createRows = $createStatement->fetchAll();
            $createSql = $createRows[0]['Create View'] ?? null;
            if (!is_string($createSql)) {
                continue;
            }
            $definition = (new MySqlViewDefinitionParser($this->analyzer))->fromCreateStatement($createSql);
            if ($definition !== null) {
                $definitions[$viewName] = $definition;
            }
        }

        return $definitions;
    }
}
