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
use Tests\Fake\Failure;
use Tests\Fake\PostgreSqlParity;
use ZtdQuery\Adapter\Pdo\ZtdPdo;

/**
 * @requires extension pdo_pgsql
 * @group integration
 * @group postgres
 */
#[CoversNothing]
#[Large]
final class CheckConstraintParityTest extends TestCase
{
    /**
     * @return iterable<string, array{list<string>, list<string>, string, string}>
     */
    public static function providerStatements(): iterable
    {
        $rows = ['CREATE TABLE t (id INT PRIMARY KEY, a INT NOT NULL, b INT, c INT, CONSTRAINT cb CHECK (b > 0), CONSTRAINT cc CHECK (c > 0))', 'INSERT INTO t VALUES (1, 1, 1, 1), (2, 1, 1, 1), (5, 1, 1, 1)'];
        $typed = ['CREATE TABLE t (id INT PRIMARY KEY, s TEXT, f BOOLEAN, n NUMERIC(6,2), d DATE, q INT, CONSTRAINT cq CHECK (q > 0))', 'INSERT INTO t VALUES (1, \'x\', true, 1, \'2024-01-02\', 1)'];
        yield 'the failing row described: INSERT INTO t VALUES (3, 1, 1, -1), (4, 1, -1, 1)' => [[], $rows, 'INSERT INTO t VALUES (3, 1, 1, -1), (4, 1, -1, 1)', "violates check constraint \"cc\"\nDETAIL:  Failing row contains (3, 1, 1, -1)."];
        yield 'the failing row described: UPDATE t SET b = -1 WHERE id = 2' => [[], $rows, 'UPDATE t SET b = -1 WHERE id = 2', "violates check constraint \"cb\"\nDETAIL:  Failing row contains (2, 1, -1, 1)."];
        yield 'the failing row described: INSERT INTO t VALUES (2, \'a, "b"\', false, 2.5, \'2024-03-04\', -1)' => [[], $typed, 'INSERT INTO t VALUES (2, \'a, "b"\', false, 2.5, \'2024-03-04\', -1)', "violates check constraint \"cq\"\nDETAIL:  Failing row contains (2, a, \"b\", f, 2.50, 2024-03-04, -1)."];
        yield 'the failing row described: INSERT INTO t (id, q) VALUES (2, -1)' => [[], $typed, 'INSERT INTO t (id, q) VALUES (2, -1)', "violates check constraint \"cq\"\nDETAIL:  Failing row contains (2, null, null, null, null, -1)."];
        yield 'the failing row described: INSERT INTO t VALUES (2, repeat(\'é\', 40), true, 0, NULL, -1)' => [[], $typed, 'INSERT INTO t VALUES (2, repeat(\'é\', 40), true, 0, NULL, -1)', "violates check constraint \"cq\"\nDETAIL:  Failing row contains (2, " . str_repeat('é', 32) . '..., t, 0.00, null, -1).'];
        $domain = ['CREATE DOMAIN posint AS INT CONSTRAINT posint_positive CHECK (VALUE > 0)', 'CREATE TABLE t (id INT PRIMARY KEY, q posint)'];
        yield 'a domain of the database: INSERT INTO t VALUES (1, -1)' => [$domain, [], 'INSERT INTO t VALUES (1, -1)', 'value for domain posint violates check constraint "posint_positive"'];
        yield 'a domain of the database: INSERT INTO t VALUES (1, 5), (2, NULL)' => [$domain, [], 'INSERT INTO t VALUES (1, 5), (2, NULL)', ''];
        yield 'a domain of the database: UPDATE t SET q = q - 6' => [$domain, ['INSERT INTO t VALUES (1, 5)'], 'UPDATE t SET q = q - 6', 'value for domain posint violates check constraint "posint_positive"'];
        yield 'the first row refused: INSERT INTO t VALUES (3, 1, 1, -1), (4, 1, -1, 1)' => [[], $rows, 'INSERT INTO t VALUES (3, 1, 1, -1), (4, 1, -1, 1)', 'violates check constraint "cc"'];
        yield 'the first row refused: INSERT INTO t VALUES (3, 1, -1, 1), (1, 1, 1, 1)' => [[], $rows, 'INSERT INTO t VALUES (3, 1, -1, 1), (1, 1, 1, 1)', 'violates check constraint "cb"'];
        yield 'the first row refused: INSERT INTO t VALUES (3, 1, -1, 1), (4, NULL, 1, 1)' => [[], $rows, 'INSERT INTO t VALUES (3, 1, -1, 1), (4, NULL, 1, 1)', 'violates check constraint "cb"'];
        yield 'the first row refused: INSERT INTO t VALUES (1, 1, -1, 1)' => [[], $rows, 'INSERT INTO t VALUES (1, 1, -1, 1)', 'violates check constraint "cb"'];
        yield 'the first row refused: UPDATE t SET b = CASE id WHEN 5 THEN -1 ELSE b END, c = CASE id WHEN 2 THEN -1 ELSE c END' => [[], $rows, 'UPDATE t SET b = CASE id WHEN 5 THEN -1 ELSE b END, c = CASE id WHEN 2 THEN -1 ELSE c END', 'violates check constraint "cc"'];
        yield 'the first row refused: UPDATE t SET b = CASE id WHEN 1 THEN -1 ELSE b END, id = CASE id WHEN 2 THEN 5 ELSE id END' => [[], $rows, 'UPDATE t SET b = CASE id WHEN 1 THEN -1 ELSE b END, id = CASE id WHEN 2 THEN 5 ELSE id END', 'violates check constraint "cb"'];
        yield 'the first row refused: INSERT INTO t VALUES (1, 1, -1, 1) ON CONFLICT (id) DO UPDATE SET b = 7' => [[], $rows, 'INSERT INTO t VALUES (1, 1, -1, 1) ON CONFLICT (id) DO UPDATE SET b = 7', 'violates check constraint "cb"'];
        yield 'the first row refused: INSERT INTO t VALUES (1, 1, 1, 1), (3, 1, -1, 1) ON CONFLICT (id) DO UPDATE SET c = -7' => [[], $rows, 'INSERT INTO t VALUES (1, 1, 1, 1), (3, 1, -1, 1) ON CONFLICT (id) DO UPDATE SET c = -7', 'violates check constraint "cc"'];
        yield 'the first row refused: INSERT INTO t VALUES (1, 1, -1, 1) ON CONFLICT DO NOTHING' => [[], $rows, 'INSERT INTO t VALUES (1, 1, -1, 1) ON CONFLICT DO NOTHING', 'violates check constraint "cb"'];
        yield 'declared in the session: INSERT INTO t VALUES (2000, -1, -1, -5)' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CHECK (a > 0), b INT CHECK (b > 0) CHECK (b < 100), c INT CHECK (a < c), CHECK (b > a), CONSTRAINT zz CHECK (id > 0), CONSTRAINT aa CHECK (id < 1000))', 'INSERT INTO t VALUES (1, 5, 50, 60)'], 'INSERT INTO t VALUES (2000, -1, -1, -5)', 'violates check constraint "aa"'];
        yield 'declared in the session: INSERT INTO t VALUES (2, -1, 5, 6)' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CHECK (a > 0), b INT CHECK (b > 0) CHECK (b < 100), c INT CHECK (a < c), CHECK (b > a), CONSTRAINT zz CHECK (id > 0), CONSTRAINT aa CHECK (id < 1000))', 'INSERT INTO t VALUES (1, 5, 50, 60)'], 'INSERT INTO t VALUES (2, -1, 5, 6)', 'violates check constraint "t_a_check"'];
        yield 'declared in the session: INSERT INTO t VALUES (2, 1, 500, 6)' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CHECK (a > 0), b INT CHECK (b > 0) CHECK (b < 100), c INT CHECK (a < c), CHECK (b > a), CONSTRAINT zz CHECK (id > 0), CONSTRAINT aa CHECK (id < 1000))', 'INSERT INTO t VALUES (1, 5, 50, 60)'], 'INSERT INTO t VALUES (2, 1, 500, 6)', 'violates check constraint "t_b_check1"'];
        yield 'declared in the session: INSERT INTO t VALUES (2, 5, 2, 6)' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CHECK (a > 0), b INT CHECK (b > 0) CHECK (b < 100), c INT CHECK (a < c), CHECK (b > a), CONSTRAINT zz CHECK (id > 0), CONSTRAINT aa CHECK (id < 1000))', 'INSERT INTO t VALUES (1, 5, 50, 60)'], 'INSERT INTO t VALUES (2, 5, 2, 6)', 'violates check constraint "t_check1"'];
        yield 'declared in the session: INSERT INTO t VALUES (2, NULL, NULL, NULL)' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CHECK (a > 0), b INT CHECK (b > 0) CHECK (b < 100), c INT CHECK (a < c), CHECK (b > a), CONSTRAINT zz CHECK (id > 0), CONSTRAINT aa CHECK (id < 1000))', 'INSERT INTO t VALUES (1, 5, 50, 60)'], 'INSERT INTO t VALUES (2, NULL, NULL, NULL)', ''];
        yield 'declared in the session: UPDATE t SET a = -1' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CHECK (a > 0), b INT CHECK (b > 0) CHECK (b < 100), c INT CHECK (a < c), CHECK (b > a), CONSTRAINT zz CHECK (id > 0), CONSTRAINT aa CHECK (id < 1000))', 'INSERT INTO t VALUES (1, 5, 50, 60)'], 'UPDATE t SET a = -1', 'violates check constraint "t_a_check"'];
        yield 'declared in the session: UPDATE t SET b = 1000' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CHECK (a > 0), b INT CHECK (b > 0) CHECK (b < 100), c INT CHECK (a < c), CHECK (b > a), CONSTRAINT zz CHECK (id > 0), CONSTRAINT aa CHECK (id < 1000))', 'INSERT INTO t VALUES (1, 5, 50, 60)'], 'UPDATE t SET b = 1000', 'violates check constraint "t_b_check1"'];
        yield 'declared in the session: UPDATE t SET b = 6 WHERE id = 1' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CHECK (a > 0), b INT CHECK (b > 0) CHECK (b < 100), c INT CHECK (a < c), CHECK (b > a), CONSTRAINT zz CHECK (id > 0), CONSTRAINT aa CHECK (id < 1000))', 'INSERT INTO t VALUES (1, 5, 50, 60)'], 'UPDATE t SET b = 6 WHERE id = 1', ''];
        yield 'declared in the session: INSERT INTO t VALUES (1, 5, 50, 60) ON CONFLICT (id) DO UPDATE SET a = -5' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CHECK (a > 0), b INT CHECK (b > 0) CHECK (b < 100), c INT CHECK (a < c), CHECK (b > a), CONSTRAINT zz CHECK (id > 0), CONSTRAINT aa CHECK (id < 1000))', 'INSERT INTO t VALUES (1, 5, 50, 60)'], 'INSERT INTO t VALUES (1, 5, 50, 60) ON CONFLICT (id) DO UPDATE SET a = -5', 'violates check constraint "t_a_check"'];
        yield 'declared in the session: INSERT INTO t VALUES (1, 5, 50, 60) ON CONFLICT DO NOTHING' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CHECK (a > 0), b INT CHECK (b > 0) CHECK (b < 100), c INT CHECK (a < c), CHECK (b > a), CONSTRAINT zz CHECK (id > 0), CONSTRAINT aa CHECK (id < 1000))', 'INSERT INTO t VALUES (1, 5, 50, 60)'], 'INSERT INTO t VALUES (1, 5, 50, 60) ON CONFLICT DO NOTHING', ''];
        yield 'declared in the session: INSERT INTO t VALUES (3, -5, 50, 60) ON CONFLICT DO NOTHING' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CHECK (a > 0), b INT CHECK (b > 0) CHECK (b < 100), c INT CHECK (a < c), CHECK (b > a), CONSTRAINT zz CHECK (id > 0), CONSTRAINT aa CHECK (id < 1000))', 'INSERT INTO t VALUES (1, 5, 50, 60)'], 'INSERT INTO t VALUES (3, -5, 50, 60) ON CONFLICT DO NOTHING', 'violates check constraint "t_a_check"'];
        yield 'declared in the session: INSERT INTO t SELECT 3, -1, 50, 60' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CHECK (a > 0), b INT CHECK (b > 0) CHECK (b < 100), c INT CHECK (a < c), CHECK (b > a), CONSTRAINT zz CHECK (id > 0), CONSTRAINT aa CHECK (id < 1000))', 'INSERT INTO t VALUES (1, 5, 50, 60)'], 'INSERT INTO t SELECT 3, -1, 50, 60', 'violates check constraint "t_a_check"'];
        yield 'read from the database: INSERT INTO t VALUES (3, -1)' => [['CREATE TABLE t (id INT PRIMARY KEY, qty INT NOT NULL CHECK (qty >= 0), CONSTRAINT "Cap" CHECK (qty < 100))'], ['INSERT INTO t VALUES (1, 5), (2, 5)'], 'INSERT INTO t VALUES (3, -1)', 'violates check constraint "t_qty_check"'];
        yield 'read from the database: UPDATE t SET qty = -1 WHERE id = 2' => [['CREATE TABLE t (id INT PRIMARY KEY, qty INT NOT NULL CHECK (qty >= 0), CONSTRAINT "Cap" CHECK (qty < 100))'], ['INSERT INTO t VALUES (1, 5), (2, 5)'], 'UPDATE t SET qty = -1 WHERE id = 2', 'violates check constraint "t_qty_check"'];
        yield 'read from the database: UPDATE t SET qty = qty - 5' => [['CREATE TABLE t (id INT PRIMARY KEY, qty INT NOT NULL CHECK (qty >= 0), CONSTRAINT "Cap" CHECK (qty < 100))'], ['INSERT INTO t VALUES (1, 5), (2, 5)'], 'UPDATE t SET qty = qty - 5', ''];
        yield 'read from the database: INSERT INTO t VALUES (3, 100)' => [['CREATE TABLE t (id INT PRIMARY KEY, qty INT NOT NULL CHECK (qty >= 0), CONSTRAINT "Cap" CHECK (qty < 100))'], ['INSERT INTO t VALUES (1, 5), (2, 5)'], 'INSERT INTO t VALUES (3, 100)', 'violates check constraint "Cap"'];
        yield 'copied by LIKE: INSERT INTO t VALUES (-1)' => [[], ['CREATE TABLE s (a INT CHECK (a > 0), CONSTRAINT named CHECK (a < 9))', 'CREATE TABLE t (LIKE s)'], 'INSERT INTO t VALUES (-1)', ''];
        yield 'copied by LIKE INCLUDING CONSTRAINTS: INSERT INTO t VALUES (-1)' => [[], ['CREATE TABLE s (a INT CHECK (a > 0), CONSTRAINT named CHECK (a < 9))', 'CREATE TABLE t (LIKE s INCLUDING CONSTRAINTS)'], 'INSERT INTO t VALUES (-1)', 'violates check constraint "s_a_check"'];
        yield 'copied by LIKE INCLUDING CONSTRAINTS: INSERT INTO t VALUES (10)' => [[], ['CREATE TABLE s (a INT CHECK (a > 0), CONSTRAINT named CHECK (a < 9))', 'CREATE TABLE t (LIKE s INCLUDING CONSTRAINTS)'], 'INSERT INTO t VALUES (10)', 'violates check constraint "named"'];
        yield 'named: CREATE TABLE t (a INT CHECK (a>0), CONSTRAINT t_a_check CHECK (a<9))' => [[], [], 'CREATE TABLE t (a INT CHECK (a>0), CONSTRAINT t_a_check CHECK (a<9))', 'check constraint "t_a_check" already exists'];
        yield 'named: CREATE TABLE t (a INT, CONSTRAINT x CHECK (a>0), CONSTRAINT X CHECK (a<9))' => [[], [], 'CREATE TABLE t (a INT, CONSTRAINT x CHECK (a>0), CONSTRAINT X CHECK (a<9))', 'check constraint "x" already exists'];
        yield 'named after the names before them: INSERT INTO t VALUES (9)' => [[], ['CREATE TABLE t (a INT, CONSTRAINT t_check CHECK (a > 0), CHECK (a < 9), CHECK (a <> 5), CHECK (a::text <> \'7\' AND a <> 8))'], 'INSERT INTO t VALUES (9)', 'violates check constraint "t_a_check"'];
        yield 'named after the names before them: INSERT INTO t VALUES (5)' => [[], ['CREATE TABLE t (a INT, CONSTRAINT t_check CHECK (a > 0), CHECK (a < 9), CHECK (a <> 5), CHECK (a::text <> \'7\' AND a <> 8))'], 'INSERT INTO t VALUES (5)', 'violates check constraint "t_a_check1"'];
        yield 'named after the names before them: INSERT INTO t VALUES (7)' => [[], ['CREATE TABLE t (a INT, CONSTRAINT t_check CHECK (a > 0), CHECK (a < 9), CHECK (a <> 5), CHECK (a::text <> \'7\' AND a <> 8))'], 'INSERT INTO t VALUES (7)', 'violates check constraint "t_a_check2"'];
        yield 'named after the names before them: INSERT INTO t VALUES (-1)' => [[], ['CREATE TABLE t (a INT, CONSTRAINT t_check CHECK (a > 0), CHECK (a < 9), CHECK (a <> 5), CHECK (a::text <> \'7\' AND a <> 8))'], 'INSERT INTO t VALUES (-1)', 'violates check constraint "t_check"'];
        yield 'kept by a partition: INSERT INTO t VALUES (-1)' => [[], ['CREATE TABLE p (a INT CHECK (a > 0)) PARTITION BY RANGE (a)', 'CREATE TABLE t PARTITION OF p FOR VALUES FROM (MINVALUE) TO (100)'], 'INSERT INTO t VALUES (-1)', 'violates check constraint "p_a_check"'];
        yield 'kept by a partition: INSERT INTO t VALUES (5)' => [[], ['CREATE TABLE p (a INT CHECK (a > 0)) PARTITION BY RANGE (a)', 'CREATE TABLE t PARTITION OF p FOR VALUES FROM (MINVALUE) TO (100)'], 'INSERT INTO t VALUES (5)', ''];
        yield 'written by MERGE: MERGE INTO t USING (VALUES (1, -1), (2, 3)) AS s (id, qty) ON t.id = s.id WHEN MATCHED THEN UPDATE SET qty = s.qty WHEN NOT MATCHED THEN INSERT VALUES (s.id, s.qty)' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, qty INT CHECK (qty >= 0))', 'INSERT INTO t VALUES (1, 5)'], 'MERGE INTO t USING (VALUES (1, -1), (2, 3)) AS s (id, qty) ON t.id = s.id WHEN MATCHED THEN UPDATE SET qty = s.qty WHEN NOT MATCHED THEN INSERT VALUES (s.id, s.qty)', 'violates check constraint "t_qty_check"'];
        yield 'written by MERGE: MERGE INTO t USING (VALUES (1, 1), (2, -3)) AS s (id, qty) ON t.id = s.id WHEN MATCHED THEN UPDATE SET qty = s.qty WHEN NOT MATCHED THEN INSERT VALUES (s.id, s.qty)' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, qty INT CHECK (qty >= 0))', 'INSERT INTO t VALUES (1, 5)'], 'MERGE INTO t USING (VALUES (1, 1), (2, -3)) AS s (id, qty) ON t.id = s.id WHEN MATCHED THEN UPDATE SET qty = s.qty WHEN NOT MATCHED THEN INSERT VALUES (s.id, s.qty)', 'violates check constraint "t_qty_check"'];
        yield 'written by MERGE: MERGE INTO t USING (VALUES (1, 1), (2, 3)) AS s (id, qty) ON t.id = s.id WHEN MATCHED THEN UPDATE SET qty = s.qty WHEN NOT MATCHED THEN INSERT VALUES (s.id, s.qty)' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, qty INT CHECK (qty >= 0))', 'INSERT INTO t VALUES (1, 5)'], 'MERGE INTO t USING (VALUES (1, 1), (2, 3)) AS s (id, qty) ON t.id = s.id WHEN MATCHED THEN UPDATE SET qty = s.qty WHEN NOT MATCHED THEN INSERT VALUES (s.id, s.qty)', ''];
    }

    /**
     * @param list<string> $physical
     * @param list<string> $setup
     */
    #[DataProvider('providerStatements')]
    public function testZtdRefusesWhatPostgreSqlRefuses(array $physical, array $setup, string $sql, string $refusal): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(PostgreSqlRelease::fromEnvironment())->getData(Endpoint::class);
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
        $native = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
        $nativeSchema = PostgreSqlParity::schema($native);
        $raw = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
        $ztdSchema = PostgreSqlParity::schema($raw);

        try {
            array_map(static fn (string $statement): int|false => $native->exec($statement), [...$physical, ...$setup]);
            $nativeRefusal = Failure::of($native, $sql);
            $expectedRows = PostgreSqlParity::outcome($native, 'SELECT * FROM t');

            array_map(static fn (string $statement): int|false => $raw->exec($statement), $physical);
            $ztd = ZtdPdo::fromPdo($raw);
            array_map(static fn (string $statement): int|false => $ztd->exec($statement), $setup);
            $ztdRefusal = Failure::of($ztd, $sql);
            $actualRows = PostgreSqlParity::outcome($ztd, 'SELECT * FROM t');
            $physicalRows = PostgreSqlParity::outcome($raw, 'SELECT * FROM t');
        } finally {
            $native->exec(sprintf('DROP SCHEMA IF EXISTS "%s" CASCADE', $nativeSchema));
            $raw->exec(sprintf('DROP SCHEMA IF EXISTS "%s" CASCADE', $ztdSchema));
        }

        self::assertStringContainsString($refusal, $nativeRefusal);
        self::assertStringContainsString($refusal, $ztdRefusal);
        self::assertSame($nativeRefusal === '', $ztdRefusal === '');
        self::assertSame($expectedRows, $actualRows);
        self::assertContains($physicalRows, [['rows', []], ['error', 'failed']]);
    }
}
