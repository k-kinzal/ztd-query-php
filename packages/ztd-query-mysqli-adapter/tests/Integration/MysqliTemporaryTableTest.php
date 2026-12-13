<?php

declare(strict_types=1);

namespace Tests\Integration;

use Container\Endpoint;
use Container\MySqlRelease;
use mysqli;
use mysqli_result;
use mysqli_sql_exception;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use Testcontainers\Testcontainers;
use ZtdQuery\Adapter\Mysqli\ZtdMysqli;

#[CoversNothing]
#[Large]
final class MysqliTemporaryTableTest extends TestCase
{
    /**
     * @return iterable<string, array{bool, list<string>, string, string, int}>
     */
    public static function providerRefusedStatements(): iterable
    {
        $cases = [
            'DROP TEMPORARY TABLE of a base table' => [[], 'DROP TEMPORARY TABLE users', 'SELECT COUNT(*) FROM users', 2],
            'DROP TEMPORARY TABLE of a table the session created' => [['CREATE TABLE t2 (id INT)'], 'DROP TEMPORARY TABLE t2', 'SELECT COUNT(*) FROM t2', 0],
            'DROP TEMPORARY TABLE of a base table copied from a temporary table' => [['CREATE TEMPORARY TABLE t3 (id INT)', 'CREATE TABLE t5 LIKE t3'], 'DROP TEMPORARY TABLE t5', 'SELECT COUNT(*) FROM t5', 0],
            'DROP TEMPORARY TABLE of a temporary table and a base table' => [['CREATE TEMPORARY TABLE t3 (id INT)'], 'DROP TEMPORARY TABLE t3, users', 'SELECT COUNT(*) FROM t3', 0],
            'DROP TEMPORARY TABLE of a base table after a rollback' => [['CREATE TABLE t2 (id INT)', 'START TRANSACTION', 'INSERT INTO t2 VALUES (1)', 'ROLLBACK'], 'DROP TEMPORARY TABLE t2', 'SELECT COUNT(*) FROM t2', 0],
        ];
        foreach ($cases as $name => $case) {
            yield "{$name} (MySQL)" => [false, ...$case];
            yield "{$name} (ZTD)" => [true, ...$case];
        }
    }

    /**
     * @return iterable<string, array{bool, list<string>, string, string}>
     */
    public static function providerDroppedTables(): iterable
    {
        $cases = [
            'DROP TEMPORARY TABLE of a temporary table' => [['CREATE TEMPORARY TABLE t3 (id INT)'], 'DROP TEMPORARY TABLE t3', 't3'],
            'DROP TEMPORARY TABLE of a temporary copy of a table' => [['CREATE TEMPORARY TABLE t3 LIKE users'], 'DROP TEMPORARY TABLE t3', 't3'],
            'DROP TEMPORARY TABLE of a temporary table created from a query' => [['CREATE TEMPORARY TABLE t3 AS SELECT id FROM users'], 'DROP TEMPORARY TABLE t3', 't3'],
            'DROP TEMPORARY TABLE of a renamed temporary table' => [['CREATE TEMPORARY TABLE t3 (id INT)', 'ALTER TABLE t3 RENAME TO t4'], 'DROP TEMPORARY TABLE t4', 't4'],
            'DROP TEMPORARY TABLE of an altered temporary table' => [['CREATE TEMPORARY TABLE t3 (id INT)', 'ALTER TABLE t3 ADD COLUMN v INT'], 'DROP TEMPORARY TABLE t3', 't3'],
            'DROP TEMPORARY TABLE of a temporary table after a rollback' => [['CREATE TEMPORARY TABLE t3 (id INT)', 'START TRANSACTION', 'INSERT INTO t3 VALUES (1)', 'ROLLBACK'], 'DROP TEMPORARY TABLE t3', 't3'],
            'DROP TEMPORARY TABLE of a temporary table after a rollback to a savepoint' => [['CREATE TEMPORARY TABLE t3 (id INT)', 'START TRANSACTION', 'SAVEPOINT s', 'INSERT INTO t3 VALUES (1)', 'ROLLBACK TO SAVEPOINT s', 'COMMIT'], 'DROP TEMPORARY TABLE t3', 't3'],
            'DROP TEMPORARY TABLE IF EXISTS of a temporary table and a base table' => [['CREATE TEMPORARY TABLE t3 (id INT)'], 'DROP TEMPORARY TABLE IF EXISTS t3, users', 't3'],
            'DROP TABLE of a temporary table' => [['CREATE TEMPORARY TABLE t3 (id INT)'], 'DROP TABLE t3', 't3'],
        ];
        foreach ($cases as $name => $case) {
            yield "{$name} (MySQL)" => [false, ...$case];
            yield "{$name} (ZTD)" => [true, ...$case];
        }
    }

    /**
     * @return iterable<string, array{bool, list<string>, string, string, int}>
     */
    public static function providerKeptTables(): iterable
    {
        $cases = [
            'DROP TEMPORARY TABLE IF EXISTS of a base table' => [[], 'DROP TEMPORARY TABLE IF EXISTS users', 'SELECT COUNT(*) FROM users', 2],
            'DROP TEMPORARY TABLE IF EXISTS of a table the session created' => [['CREATE TABLE t2 (id INT)'], 'DROP TEMPORARY TABLE IF EXISTS t2', 'SELECT COUNT(*) FROM t2', 0],
            'DROP TEMPORARY TABLE IF EXISTS of a temporary table and a base table' => [['CREATE TEMPORARY TABLE t3 (id INT)'], 'DROP TEMPORARY TABLE IF EXISTS t3, users', 'SELECT COUNT(*) FROM users', 2],
        ];
        foreach ($cases as $name => $case) {
            yield "{$name} (MySQL)" => [false, ...$case];
            yield "{$name} (ZTD)" => [true, ...$case];
        }
    }

    /**
     * @param list<string> $setup
     */
    #[DataProvider('providerRefusedStatements')]
    public function testDropTemporaryTableRefusesATableThatIsNotTemporaryAndKeepsIt(bool $ztd, array $setup, string $sql, string $check, int $count): void
    {
        $endpoint = Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $raw = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $raw->query('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        $connection = $ztd ? ZtdMysqli::fromMysqli($raw) : $raw;
        $connection->query("INSERT INTO users VALUES (1, 'a'), (2, 'b')");
        try {
            array_map(static fn (string $statement): mysqli_result|bool => $connection->query($statement), $setup);
            $this->expectException(mysqli_sql_exception::class);
            $this->expectExceptionCode(1051);

            $connection->query($sql);
        } finally {
            $result = $connection->query($check);
            $raw->query('DROP TABLE IF EXISTS users, t2, t5');
            $raw->close();
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertEquals([$count], $result->fetch_row());
        }
    }

    /**
     * @param list<string> $setup
     */
    #[DataProvider('providerDroppedTables')]
    public function testDropTemporaryTableDropsATemporaryTable(bool $ztd, array $setup, string $sql, string $table): void
    {
        $endpoint = Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $raw = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $raw->query('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        $connection = $ztd ? ZtdMysqli::fromMysqli($raw) : $raw;
        $connection->query("INSERT INTO users VALUES (1, 'a'), (2, 'b')");
        try {
            array_map(static fn (string $statement): mysqli_result|bool => $connection->query($statement), $setup);
            $connection->query($sql);

            $this->expectExceptionMessage("Table '{$endpoint->database}.{$table}' doesn't exist");

            $connection->query("SELECT COUNT(*) FROM {$table}");
        } finally {
            $raw->query('DROP TABLE IF EXISTS users, t2, t5');
            $raw->close();
        }
    }

    /**
     * @param list<string> $setup
     */
    #[DataProvider('providerKeptTables')]
    public function testDropTemporaryTableIfExistsKeepsATableThatIsNotTemporary(bool $ztd, array $setup, string $sql, string $check, int $count): void
    {
        $endpoint = Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $raw = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $raw->query('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        $connection = $ztd ? ZtdMysqli::fromMysqli($raw) : $raw;
        $connection->query("INSERT INTO users VALUES (1, 'a'), (2, 'b')");
        try {
            array_map(static fn (string $statement): mysqli_result|bool => $connection->query($statement), $setup);
            $connection->query($sql);
            $result = $connection->query($check);

            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertEquals([$count], $result->fetch_row());
        } finally {
            $raw->query('DROP TABLE IF EXISTS users, t2, t5');
            $raw->close();
        }
    }
}
