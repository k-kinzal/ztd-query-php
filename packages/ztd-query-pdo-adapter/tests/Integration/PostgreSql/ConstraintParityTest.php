<?php

declare(strict_types=1);

namespace Tests\Integration\PostgreSql;

use Container\Endpoint;
use Container\PostgreSqlRelease;
use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use Tests\Fake\PostgreSqlParity;
use ZtdQuery\Adapter\Pdo\ZtdPdo;

/**
 * @requires extension pdo_pgsql
 * @group integration
 * @group postgres
 */
#[CoversNothing]
#[Large]
final class ConstraintParityTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function providerStatements(): iterable
    {
        yield '#515 UPDATE to NULL in a NOT NULL column' => ['UPDATE t SET name = NULL WHERE id = 2'];
        yield '#515 UPDATE onto a UNIQUE value another row holds' => ["UPDATE t SET email = 'a@example.com' WHERE id = 2"];
        yield '#515 UPDATE onto a primary key another row holds' => ['UPDATE t SET id = 1 WHERE id = 2'];
        yield 'UPDATE shifting keys up collides with a row not yet updated' => ['UPDATE t SET id = id + 1'];
        yield 'UPDATE shifting keys down never collides' => ['UPDATE t SET id = id - 1'];
        yield 'UPDATE shifting keys clear of each other' => ['UPDATE t SET id = id * 10 WHERE id > 1'];
        yield 'UPDATE swapping UNIQUE values is checked row by row' => ["UPDATE t SET email = CASE id WHEN 1 THEN 'b@example.com' WHEN 2 THEN 'a@example.com' ELSE email END"];
        yield 'UPDATE to NULL in a UNIQUE column' => ['UPDATE t SET email = NULL'];
        yield '#528 DO UPDATE onto a primary key another row holds' => ["INSERT INTO t (id, name, email) VALUES (1, 'n', 'n') ON CONFLICT (id) DO UPDATE SET id = 2"];
        yield '#528 DO UPDATE to NULL in a NOT NULL column' => ["INSERT INTO t (id, name, email) VALUES (1, 'n', 'n') ON CONFLICT (id) DO UPDATE SET name = NULL"];
        yield '#528 DO UPDATE onto a UNIQUE value another row holds' => ["INSERT INTO t (id, name, email) VALUES (1, 'n', 'n') ON CONFLICT (id) DO UPDATE SET email = 'b@example.com'"];
        yield '#528 inserted row colliding on a key the target does not name' => ["INSERT INTO t (id, name, email) VALUES (5, 'n', 'a@example.com') ON CONFLICT (id) DO UPDATE SET email = excluded.email"];
        yield 'DO UPDATE resolving a conflict on the key the target names' => ["INSERT INTO t (id, name, email) VALUES (2, 'n', 'a@example.com') ON CONFLICT (email) DO UPDATE SET name = excluded.name"];
        yield 'DO UPDATE of the same row twice' => ["INSERT INTO t (id, name, email) VALUES (1, 'x', 'z'), (1, 'y', 'w') ON CONFLICT (id) DO UPDATE SET email = excluded.email"];
        yield 'DO UPDATE of a row the statement inserted' => ["INSERT INTO t (id, name, email) VALUES (5, 'x', 'z'), (5, 'y', 'w') ON CONFLICT (id) DO UPDATE SET email = excluded.email"];
        yield 'DO UPDATE with a NULL in the proposed row' => ["INSERT INTO t (id, name, email) VALUES (1, NULL, 'z') ON CONFLICT (id) DO UPDATE SET name = 'q'"];
        yield 'DO NOTHING colliding on a key the target does not name' => ["INSERT INTO t (id, name, email) VALUES (5, 'n', 'a@example.com') ON CONFLICT (id) DO NOTHING"];
        yield 'DO NOTHING colliding on the primary key when the target is another key' => ["INSERT INTO t (id, name, email) VALUES (1, 'n', 'q@example.com') ON CONFLICT (email) DO NOTHING"];
        yield 'DO NOTHING without a target' => ["INSERT INTO t (id, name, email) VALUES (1, 'x', 'q@example.com'), (5, 'y', 'z') ON CONFLICT DO NOTHING"];
    }

    #[DataProvider('providerStatements')]
    public function testZtdAgreesWithPostgreSql(string $sql): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(PostgreSqlRelease::fromEnvironment())->getData(Endpoint::class);
        $table = 'CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL, email VARCHAR(100) UNIQUE)';
        $rows = "INSERT INTO t (id, name, email) VALUES (1, 'a', 'a@example.com'), (2, 'b', 'b@example.com'), (3, 'c', 'c@example.com')";
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];

        $native = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
        $nativeSchema = PostgreSqlParity::schema($native);
        $raw = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
        $ztdSchema = PostgreSqlParity::schema($raw);

        try {
            $native->exec($table);
            $native->exec($rows);
            $expected = PostgreSqlParity::outcome($native, $sql);
            $expectedRows = PostgreSqlParity::rows($native, 'SELECT * FROM t');

            $raw->exec($table);
            $ztd = ZtdPdo::fromPdo($raw);
            $ztd->exec($rows);
            $actual = PostgreSqlParity::outcome($ztd, $sql, $expected[0] === 'changed');
            $actualRows = PostgreSqlParity::rows($ztd, 'SELECT * FROM t');
            $physical = PostgreSqlParity::rows($raw, 'SELECT * FROM t');
        } finally {
            $native->exec(sprintf('DROP SCHEMA IF EXISTS "%s" CASCADE', $nativeSchema));
            $raw->exec(sprintf('DROP SCHEMA IF EXISTS "%s" CASCADE', $ztdSchema));
        }

        self::assertSame($expected, $actual);
        self::assertSame($expectedRows, $actualRows);
        self::assertSame([], $physical);
    }
}
