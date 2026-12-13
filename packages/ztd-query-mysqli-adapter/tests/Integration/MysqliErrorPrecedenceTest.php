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
final class MysqliErrorPrecedenceTest extends TestCase
{
    /**
     * @return iterable<string, array{string, int, string, bool}>
     */
    public static function providerStatements(): iterable
    {
        yield 'CREATE TABLE ... LIKE of itself' => ['CREATE TABLE users LIKE users', 1066, "Not unique table/alias: 'users'", true];
        yield 'CREATE TABLE IF NOT EXISTS ... LIKE of itself' => ['CREATE TABLE IF NOT EXISTS users LIKE users', 1066, "Not unique table/alias: 'users'", true];
        yield 'CREATE TEMPORARY TABLE ... LIKE of itself' => ['CREATE TEMPORARY TABLE users LIKE users', 1066, "Not unique table/alias: 'users'", true];
        yield 'CREATE TABLE ... LIKE of an unknown table itself' => ['CREATE TABLE nosuch LIKE nosuch', 1066, "Not unique table/alias: 'nosuch'", true];
        yield 'CREATE TABLE ... LIKE of an unknown table onto one that exists' => ['CREATE TABLE users LIKE nosuch', 1146, ".nosuch' doesn't exist", false];
        yield 'CREATE TABLE IF NOT EXISTS ... LIKE of an unknown table onto one that exists' => ['CREATE TABLE IF NOT EXISTS users LIKE nosuch', 1146, ".nosuch' doesn't exist", false];
        yield 'recursive CTE without a UNION as the target of a DELETE' => ['WITH RECURSIVE users AS (TABLE users) DELETE FROM users', 3573, "Recursive Common Table Expression 'users' should contain a UNION", true];
        yield 'recursive CTE of an unknown name without a UNION as the target of a DELETE' => ['WITH RECURSIVE _x AS (TABLE _x) DELETE FROM _x', 3573, "Recursive Common Table Expression '_x' should contain a UNION", true];
        yield 'recursive CTE without a UNION as the target of an UPDATE' => ["WITH RECURSIVE users AS (SELECT * FROM users) UPDATE users SET name = 'x'", 3573, "Recursive Common Table Expression 'users' should contain a UNION", true];
        yield 'recursive CTE without a UNION joined to an UPDATE' => ["WITH RECURSIVE r AS (SELECT id FROM r) UPDATE users JOIN r ON 1 SET users.name = 'x'", 3573, "Recursive Common Table Expression 'r' should contain a UNION", true];
        yield 'recursive CTE without a UNION read by INSERT ... SELECT' => ['INSERT INTO users WITH RECURSIVE r AS (SELECT id, name FROM r) SELECT * FROM r', 3573, "Recursive Common Table Expression 'r' should contain a UNION", true];
        yield 'recursive CTE without a UNION read by SELECT' => ['WITH RECURSIVE r AS (SELECT id FROM r) SELECT * FROM r', 3573, "Recursive Common Table Expression 'r' should contain a UNION", false];
        yield 'parenthesized recursive CTE without a UNION' => ['WITH RECURSIVE r AS ((SELECT id FROM r)) DELETE FROM r', 3573, "Recursive Common Table Expression 'r' should contain a UNION", true];
        yield 'recursive CTE without a UNION and an unknown column in it' => ['WITH RECURSIVE r AS (SELECT users.nosuch FROM r JOIN users) DELETE FROM users WHERE id IN (SELECT id FROM r)', 3573, "Recursive Common Table Expression 'r' should contain a UNION", true];
        yield 'recursive CTE reading itself first as the target of a DELETE' => ['WITH RECURSIVE r AS (SELECT id FROM r UNION ALL SELECT 1) DELETE FROM r', 3574, "Recursive Common Table Expression 'r' should have one or more non-recursive query blocks followed by one or more recursive ones", true];
        yield 'recursive CTE reading itself in every query block as the target of a DELETE' => ['WITH RECURSIVE r AS (SELECT id FROM r UNION ALL SELECT id FROM r) DELETE FROM r', 3574, "Recursive Common Table Expression 'r' should have one or more non-recursive query blocks followed by one or more recursive ones", true];
        yield 'recursive CTE without a UNION and a DELETE of an unknown table' => ['WITH RECURSIVE r AS (SELECT id FROM r) DELETE FROM nosuch WHERE id IN (SELECT id FROM r)', 1146, ".nosuch' doesn't exist", false];
        yield 'repeated alias and a DELETE of an unknown table' => ['DELETE FROM nosuch WHERE id IN (SELECT 1 FROM users, users)', 1066, "Not unique table/alias: 'users'", true];
    }

    #[DataProvider('providerStatements')]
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
            $raw->query('DROP TABLE IF EXISTS users');
            $raw->close();
        }
    }

    #[DataProvider('providerStatements')]
    public function testZtdRefusesTheStatementWithTheErrorMySqlRaises(string $sql, int $error, string $message, bool $refusedByZtd): void
    {
        $endpoint = Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $raw = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $raw->query('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        try {
            $ztd = ZtdMysqli::fromMysqli($raw);

            $this->expectExceptionMessage(($refusedByZtd ? 'ZTD Invalid Statement: ' : '') . $message);

            $ztd->query($sql);
        } finally {
            $raw->query('DROP TABLE IF EXISTS users');
            $raw->close();
        }
    }
}
