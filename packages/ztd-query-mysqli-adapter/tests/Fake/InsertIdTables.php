<?php

declare(strict_types=1);

namespace Tests\Fake;

use mysqli;
use RuntimeException;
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

    /**
     * Run the statements, each SQL text or a prepared SQL text with its parameters, and answer what LAST_INSERT_ID()
     * answers after each one, then the rows of numbered ordered by id; or how the first refused statement was refused.
     *
     * @param list<string|array{string, list<mixed>}> $statements
     *
     * @return list<mixed>
     * @throws RuntimeException When a query returns no result.
     */
    public static function trace(mysqli $connection, array $statements): array
    {
        $trace = [];
        foreach ($statements as $statement) {
            $failure = MysqliRows::failure(static fn () => self::run($connection, $statement));
            if ($failure !== null) {
                $trace[] = ['refused', ...$failure];

                return $trace;
            }
            $trace[] = MysqliRows::of($connection, 'SELECT LAST_INSERT_ID() AS id');
        }
        $trace[] = MysqliRows::of($connection, 'SELECT id, name FROM numbered ORDER BY id');

        return $trace;
    }

    /**
     * Run one statement, SQL text or a prepared SQL text with its parameters.
     *
     * @param string|array{string, list<mixed>} $statement
     * @throws RuntimeException When the statement is not prepared.
     */
    public static function run(mysqli $connection, string|array $statement): void
    {
        if (!is_array($statement)) {
            $connection->query($statement);

            return;
        }
        $prepared = $connection->prepare($statement[0]);
        if ($prepared === false) {
            throw new RuntimeException('The statement was not prepared: ' . $statement[0]);
        }
        $prepared->execute($statement[1]);
        $prepared->close();
    }

    /**
     * The value the last LAST_INSERT_ID() of a trace answered, or '0' when none was asked.
     *
     * @param list<mixed> $trace
     */
    public static function lastAnswered(array $trace): string
    {
        $answered = '0';
        foreach ($trace as $entry) {
            $row = is_array($entry) && count($entry) === 1 ? ($entry[0] ?? null) : null;
            $id = is_array($row) ? ($row['id'] ?? null) : null;
            $answered = is_scalar($id) ? (string) $id : $answered;
        }

        return $answered;
    }
}
