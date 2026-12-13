<?php

declare(strict_types=1);

namespace Tests\Fake;

use ZtdQuery\Connection\ConnectionInterface;
use ZtdQuery\Connection\StatementInterface;
use ZtdQuery\Platform\ResultColumnTypeResolver;

/**
 * Answers the statements a session sends to read its server's current database and the tables of that database.
 *
 * Each table is `(id INT PRIMARY KEY, name VARCHAR(30) NOT NULL)`. Assign `database` to switch the current database
 * as `USE` or `mysqli::select_db()` would on a server.
 */
final class FakeMySqlServer implements ConnectionInterface
{
    /**
     * @param string|null $database The current database
     * @param array<string, list<string>> $tables The tables of each database
     */
    public function __construct(public ?string $database, private readonly array $tables)
    {
    }

    /**
     * Answers the current database, the tables of the current database and their definitions; every other
     * statement returns no rows.
     */
    public function query(string $sql): StatementInterface
    {
        $rows = match (true) {
            str_starts_with($sql, 'SELECT VERSION()') => [['ztd_version' => '8.0.44', 'ztd_sql_mode' => '', 'ztd_database' => $this->database]],
            $sql === 'SELECT DATABASE() AS ztd_database' => [['ztd_database' => $this->database]],
            $sql === 'SHOW TABLES' => array_map(static fn (string $table): array => ['Tables' => $table], $this->tables[$this->database ?? ''] ?? []),
            str_starts_with($sql, 'SHOW CREATE TABLE ') => [['Create Table' => 'CREATE TABLE ' . substr($sql, 18) . ' (id INT PRIMARY KEY, name VARCHAR(30) NOT NULL)']],
            default => [],
        };

        return new class ($rows) implements StatementInterface {
            /**
             * @param array<int, array<string, string|null>> $rows
             */
            public function __construct(private readonly array $rows)
            {
            }

            public function execute(?array $params = null): bool
            {
                return true;
            }

            public function fetchAll(): array
            {
                return $this->rows;
            }

            public function resultColumns(ResultColumnTypeResolver $typeResolver): array
            {
                return [];
            }

            public function rowCount(): int
            {
                return count($this->rows);
            }
        };
    }
}
