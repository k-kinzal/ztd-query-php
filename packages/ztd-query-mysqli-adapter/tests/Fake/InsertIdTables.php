<?php

declare(strict_types=1);

namespace Tests\Fake;

use mysqli;
use ZtdQuery\Adapter\Mysqli\ZtdMysqli;

/**
 * The tables the LAST_INSERT_ID() tests insert into, and the ZTD connections they run through.
 */
final class InsertIdTables
{
    /**
     * Create the tables: numbered, whose id is AUTO_INCREMENT and whose code is unique, and keyed, whose id is a plain primary key.
     */
    public static function create(mysqli $connection): void
    {
        $connection->query('CREATE TABLE numbered (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(10), code INT UNIQUE)');
        $connection->query('CREATE TABLE keyed (id INT PRIMARY KEY, name VARCHAR(10))');
    }

    /**
     * Drop the tables.
     */
    public static function drop(mysqli $connection): void
    {
        $connection->query('DROP TABLE IF EXISTS numbered');
        $connection->query('DROP TABLE IF EXISTS keyed');
    }

    /**
     * A ZTD connection made the way named: connected by its constructor, or wrapping a native connection.
     */
    public static function ztd(string $construction): ZtdMysqli
    {
        return $construction === 'fromMysqli' ? ZtdMysqli::fromMysqli(MysqliServer::connect()) : new ZtdMysqli(...MysqliServer::credentials());
    }

    /**
     * Run the statements on the connection, then answer what LAST_INSERT_ID() answers through a query, as rows, and
     * through a prepared statement, as the value.
     *
     * @param list<string> $statements
     *
     * @return array{query: array<mixed>, prepared: mixed}
     */
    public static function lastInsertId(mysqli $connection, array $statements): array
    {
        foreach ($statements as $statement) {
            $connection->query($statement);
        }
        $query = MysqliRows::of($connection, 'SELECT LAST_INSERT_ID() AS id');
        $prepared = MysqliRows::prepared($connection, 'SELECT LAST_INSERT_ID() AS id', []);
        $row = $prepared[0] ?? null;

        return ['query' => $query, 'prepared' => is_array($row) ? ($row['id'] ?? null) : null];
    }
}
