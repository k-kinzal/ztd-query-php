<?php

declare(strict_types=1);

namespace Tests\Integration;

use Container\Endpoint;
use Container\MySqlRelease;
use mysqli;
use mysqli_sql_exception;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use Testcontainers\Testcontainers;
use ZtdQuery\Adapter\Mysqli\ZtdMysqli;

#[CoversNothing]
#[Large]
final class MysqliVisibleColumnTest extends TestCase
{
    /**
     * @return array<string, array{string, int|null, string, int|null, string}>
     */
    public static function providerStatements(): array
    {
        return [
            // The statement, then MySQL's error number and message with 8.0 and 8.4, then with 8.1 to 8.3 and 9.0 and
            // later; a null error number means MySQL accepts the statement. The database holds the table `users`. ZTD
            // raises error 4028 as MySQL raises it, and refuses the others as invalid statements with MySQL's message.
            '#1539 only a FOREIGN KEY naming an unknown column' => ['CREATE TABLE t (FOREIGN KEY (x) REFERENCES t ON DELETE RESTRICT)', 1072, "Key column 'x' doesn't exist in table", 4028, 'A table must have at least one visible column.'],
            'only a functional index naming an unknown column' => ['CREATE TABLE t (INDEX ((x + 1)))', 1054, "Unknown column 'x'", 4028, 'A table must have at least one visible column.'],
            'an invisible column and a key naming an unknown column' => ['CREATE TABLE t (a INT INVISIBLE, PRIMARY KEY (x))', 1072, "Key column 'x' doesn't exist in table", 4028, 'A table must have at least one visible column.'],
            'an invisible column declared twice' => ['CREATE TABLE t (a INT INVISIBLE, a INT INVISIBLE)', 1060, "Duplicate column name 'a'", 4028, 'A table must have at least one visible column.'],
            'only an invisible column' => ['CREATE TABLE t (a INT INVISIBLE)', 4028, 'A table must have at least one visible column.', 4028, 'A table must have at least one visible column.'],
            'a column made invisible by its last attribute' => ['CREATE TABLE t (a INT VISIBLE INVISIBLE)', 4028, 'A table must have at least one visible column.', 4028, 'A table must have at least one visible column.'],
            'invisible columns and a generated one naming an unknown column' => ['CREATE TABLE t (a INT INVISIBLE, b INT AS (x) INVISIBLE)', 4028, 'A table must have at least one visible column.', 4028, 'A table must have at least one visible column.'],
            'only an invisible column, IF NOT EXISTS of a table that exists' => ['CREATE TABLE IF NOT EXISTS users (a INT INVISIBLE)', null, '', 4028, 'A table must have at least one visible column.'],
            'a column made visible by its last attribute' => ['CREATE TABLE t (a INT INVISIBLE VISIBLE)', null, '', null, ''],
        ];
    }

    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function providerRefused(): iterable
    {
        $version = getenv(MySqlRelease::VARIABLE);
        $first = !in_array(implode('.', array_slice(explode('.', $version === false || $version === '' ? MySqlRelease::DEFAULT : $version), 0, 2)), ['8.0', '8.4'], true);
        foreach (self::providerStatements() as $name => [$sql, $lateError, $lateMessage, $firstError, $firstMessage]) {
            [$error, $message] = $first ? [$firstError, $firstMessage] : [$lateError, $lateMessage];
            if ($error !== null) {
                yield $name => [$sql, $error, $message];
            }
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function providerAccepted(): iterable
    {
        $version = getenv(MySqlRelease::VARIABLE);
        $first = !in_array(implode('.', array_slice(explode('.', $version === false || $version === '' ? MySqlRelease::DEFAULT : $version), 0, 2)), ['8.0', '8.4'], true);
        foreach (self::providerStatements() as $name => [$sql, $lateError, , $firstError]) {
            if (($first ? $firstError : $lateError) === null) {
                yield $name => [$sql];
            }
        }
    }

    #[DataProvider('providerRefused')]
    public function testMySqlRaisesTheError(string $sql, int $error, string $message): void
    {
        $endpoint = Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $raw = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $raw->query('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        try {
            $this->expectException(mysqli_sql_exception::class);
            $this->expectExceptionCode($error);
            $this->expectExceptionMessage($message);

            $raw->query($sql);
        } finally {
            $raw->query('DROP TABLE IF EXISTS t');
            $raw->query('DROP TABLE IF EXISTS users');
            $raw->close();
        }
    }

    #[DataProvider('providerRefused')]
    public function testZtdRefusesTheStatementWithTheErrorMySqlRaises(string $sql, int $error, string $message): void
    {
        $endpoint = Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $raw = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $raw->query('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        try {
            $ztd = ZtdMysqli::fromMysqli($raw);

            $this->expectExceptionCode($error === 4028 ? 4028 : 0);
            $this->expectExceptionMessage(($error === 4028 ? '' : 'ZTD Invalid Statement: ') . $message);

            $ztd->query($sql);
        } finally {
            $raw->query('DROP TABLE IF EXISTS t');
            $raw->query('DROP TABLE IF EXISTS users');
            $raw->close();
        }
    }

    #[DataProvider('providerAccepted')]
    public function testMySqlAndZtdAcceptTheStatement(string $sql): void
    {
        $endpoint = Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $raw = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $raw->query('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        try {
            $ztd = ZtdMysqli::fromMysqli($raw);

            self::assertTrue($ztd->query($sql));
            self::assertTrue($raw->query($sql));
        } finally {
            $raw->query('DROP TABLE IF EXISTS t');
            $raw->query('DROP TABLE IF EXISTS users');
            $raw->close();
        }
    }
}
