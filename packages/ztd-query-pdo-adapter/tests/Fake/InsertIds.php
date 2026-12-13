<?php

declare(strict_types=1);

namespace Tests\Fake;

use PDO;

/**
 * The tables the MySQL insert key tests insert into, and what a connection reports as the key of its inserts.
 */
final class InsertIds
{
    /**
     * Create the tables: numbered, whose id is AUTO_INCREMENT and whose code is unique, and keyed, whose id is a
     * plain primary key.
     */
    public static function create(PDO $connection): void
    {
        $connection->exec('CREATE TABLE numbered (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(10), code INT UNIQUE)');
        $connection->exec('CREATE TABLE keyed (id INT PRIMARY KEY, name VARCHAR(10))');
    }

    /**
     * Drop the tables.
     */
    public static function drop(PDO $connection): void
    {
        $connection->exec('DROP TABLE IF EXISTS numbered');
        $connection->exec('DROP TABLE IF EXISTS keyed');
    }

    /**
     * Run the statements, then answer lastInsertId(), read before anything else runs, and LAST_INSERT_ID().
     *
     * @param list<string> $statements
     *
     * @return array{lastInsertId: string|false, LAST_INSERT_ID: mixed}
     */
    public static function of(PDO $connection, array $statements): array
    {
        foreach ($statements as $statement) {
            $connection->exec($statement);
        }
        $reported = $connection->lastInsertId();

        return ['lastInsertId' => $reported, 'LAST_INSERT_ID' => Rows::of($connection, 'SELECT LAST_INSERT_ID() AS id', PDO::FETCH_COLUMN)[0] ?? null];
    }
}
