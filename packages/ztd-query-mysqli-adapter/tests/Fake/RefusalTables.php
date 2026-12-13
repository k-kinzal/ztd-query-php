<?php

declare(strict_types=1);

namespace Tests\Fake;

use mysqli;
use mysqli_result;
use RuntimeException;

/**
 * The tables the refusal tests run statements against: users, with one row, and orders, whose user_id references it.
 */
final class RefusalTables
{
    /**
     * Create the tables on the server and insert the user row.
     */
    public static function create(mysqli $connection): void
    {
        $connection->query('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20) NOT NULL)');
        $connection->query('CREATE TABLE orders (id INT PRIMARY KEY, user_id INT, FOREIGN KEY (user_id) REFERENCES users (id))');
        $connection->query("INSERT INTO users VALUES (1, 'a')");
    }

    /**
     * Delete the rows the tables hold on the server, leaving them empty for ZTD to insert into its session.
     */
    public static function clear(mysqli $connection): void
    {
        $connection->query('DELETE FROM orders');
        $connection->query('DELETE FROM users');
    }

    /**
     * Drop the tables.
     */
    public static function drop(mysqli $connection): void
    {
        $connection->query('DROP TABLE IF EXISTS orders');
        $connection->query('DROP TABLE IF EXISTS users');
    }

    /**
     * The rows of users the connection reads, as id and name.
     *
     * @return list<list<string|null>>
     * @throws RuntimeException When the rows cannot be read
     */
    public static function users(mysqli $connection): array
    {
        $result = $connection->query('SELECT id, name FROM users ORDER BY id');
        if (!$result instanceof mysqli_result) {
            throw new RuntimeException('users could not be read');
        }
        /** @var list<list<string|null>> $rows */
        $rows = $result->fetch_all();

        return $rows;
    }
}
