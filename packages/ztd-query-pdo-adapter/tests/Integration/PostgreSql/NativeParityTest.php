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
final class NativeParityTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function providerStatements(): iterable
    {
        yield '#459 TABLE statement' => ['TABLE items'];
        yield 'TABLE ONLY statement' => ['TABLE ONLY items'];
        yield 'TABLE statement in a derived table' => ['SELECT * FROM (TABLE items) AS t'];
        yield 'standalone VALUES' => ["VALUES (1, 'a')"];
        yield 'unquoted table name folded to lower case' => ['SELECT * FROM ITEMS'];
        yield 'WITH inside a subquery' => ['SELECT * FROM items WHERE EXISTS (WITH c AS (SELECT 1) SELECT * FROM c)'];
        yield 'INSERT with unquoted upper-case names' => ["INSERT INTO ITEMS (ID, LABEL) VALUES (8, 'u')"];
        yield 'INSERT with a dollar-quoted value holding a row separator' => ['INSERT INTO items (id, label) VALUES (4, $$a), (b$$)'];
        yield 'INSERT with an escape string holding a row separator' => ["INSERT INTO items (id, label) VALUES (8, E'a\\'),(9,\\'b')"];
        yield 'upsert reading the target through its alias' => ["INSERT INTO items AS t VALUES (1, 1, 'dup') ON CONFLICT (id) DO UPDATE SET label = t.label || '!'"];
        yield 'UPDATE of a column list from a row' => ["UPDATE items SET (value, label) = (1, 'x') WHERE id = 3"];
        yield 'UPDATE of a column list from a subquery' => ["UPDATE items SET (value, label) = (SELECT 9, 'y') WHERE id = 3"];
        yield 'UPDATE to DEFAULT' => ['UPDATE items SET value = DEFAULT WHERE id = 1'];
        yield 'UPDATE with unquoted upper-case names' => ["UPDATE ITEMS SET LABEL = 'q' WHERE ID = 2"];
        yield 'UPDATE of an unknown column' => ['UPDATE items SET nope = 1'];
        yield 'SELECT from a table of another schema' => ['SELECT items.label FROM public.items'];
    }

    #[DataProvider('providerStatements')]
    public function testZtdAgreesWithPostgreSql(string $sql): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(PostgreSqlRelease::fromEnvironment())->getData(Endpoint::class);
        $table = 'CREATE TABLE items (id INTEGER PRIMARY KEY NOT NULL, value INTEGER, label VARCHAR(80))';
        $rows = "INSERT INTO items VALUES (1, -2, 'first'), (2, 0, NULL), (3, 7, 'O''Brien')";
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];

        $native = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
        $nativeSchema = PostgreSqlParity::schema($native);
        $raw = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
        $ztdSchema = PostgreSqlParity::schema($raw);

        try {
            $native->exec($table);
            $native->exec($rows);
            $expected = PostgreSqlParity::outcome($native, $sql);
            $expectedRows = PostgreSqlParity::rows($native, 'SELECT * FROM items ORDER BY id');

            $raw->exec($table);
            $ztd = ZtdPdo::fromPdo($raw);
            $ztd->exec($rows);
            $actual = PostgreSqlParity::outcome($ztd, $sql, $expected[0] === 'changed');
            $actualRows = PostgreSqlParity::rows($ztd, 'SELECT * FROM items ORDER BY id');
            $physical = PostgreSqlParity::rows($raw, 'SELECT * FROM items');
        } finally {
            $native->exec(sprintf('DROP SCHEMA IF EXISTS "%s" CASCADE', $nativeSchema));
            $raw->exec(sprintf('DROP SCHEMA IF EXISTS "%s" CASCADE', $ztdSchema));
        }

        self::assertSame($expected, $actual);
        self::assertSame($expectedRows, $actualRows);
        self::assertSame([], $physical);
    }
}
