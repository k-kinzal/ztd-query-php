<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Connection;

use ZtdQuery\Connection\ConnectionInterface;

/**
 * Reads what decides how a MySQL server reads SQL in a session: its version, its `sql_mode` and its current
 * database.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class MySqlServerSession
{
    /**
     * @param string|null $version The server version, such as `8.0.36`, or null when it could not be read
     * @param string $sqlMode The session's `sql_mode`
     * @param string|null $database The current database, or null when none is selected
     */
    public function __construct(
        public readonly ?string $version = null,
        public readonly string $sqlMode = '',
        public readonly ?string $database = null,
    ) {
    }

    /**
     * Reads the settings of the session a connection holds.
     */
    public static function of(ConnectionInterface $connection): self
    {
        $statement = $connection->query('SELECT VERSION() AS ztd_version, @@SESSION.sql_mode AS ztd_sql_mode, DATABASE() AS ztd_database');
        $row = $statement === false ? [] : ($statement->fetchAll()[0] ?? []);
        $version = $row['ztd_version'] ?? null;
        $sqlMode = $row['ztd_sql_mode'] ?? '';
        $database = $row['ztd_database'] ?? null;
        return new self(
            is_string($version) && $version !== '' ? $version : null,
            is_string($sqlMode) ? $sqlMode : '',
            is_string($database) && $database !== '' ? $database : null,
        );
    }
}
