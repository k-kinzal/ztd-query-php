<?php

declare(strict_types=1);

namespace Tests\Integration\Sqlite;

use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use Tests\Fake\Failure;
use Tests\Fake\PostgreSqlParity;
use ZtdQuery\Adapter\Pdo\ZtdPdo;

/**
 * @requires extension pdo_sqlite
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
        yield 'the first row refused: INSERT INTO t VALUES (3, 1, 1, -1), (4, 1, -1, 1)' => [[], $rows, 'INSERT INTO t VALUES (3, 1, 1, -1), (4, 1, -1, 1)', 'CHECK constraint failed: cc'];
        yield 'the first row refused: INSERT INTO t VALUES (3, 1, -1, 1), (1, 1, 1, 1)' => [[], $rows, 'INSERT INTO t VALUES (3, 1, -1, 1), (1, 1, 1, 1)', 'CHECK constraint failed: cb'];
        yield 'the first row refused: INSERT INTO t VALUES (3, 1, -1, 1), (4, NULL, 1, 1)' => [[], $rows, 'INSERT INTO t VALUES (3, 1, -1, 1), (4, NULL, 1, 1)', 'CHECK constraint failed: cb'];
        yield 'the first row refused: INSERT INTO t VALUES (1, 1, -1, 1)' => [[], $rows, 'INSERT INTO t VALUES (1, 1, -1, 1)', 'CHECK constraint failed: cb'];
        yield 'the first row refused: UPDATE t SET b = CASE id WHEN 5 THEN -1 ELSE b END, c = CASE id WHEN 2 THEN -1 ELSE c END' => [[], $rows, 'UPDATE t SET b = CASE id WHEN 5 THEN -1 ELSE b END, c = CASE id WHEN 2 THEN -1 ELSE c END', 'CHECK constraint failed: cc'];
        yield 'the first row refused: UPDATE t SET b = CASE id WHEN 1 THEN -1 ELSE b END, id = CASE id WHEN 2 THEN 5 ELSE id END' => [[], $rows, 'UPDATE t SET b = CASE id WHEN 1 THEN -1 ELSE b END, id = CASE id WHEN 2 THEN 5 ELSE id END', 'CHECK constraint failed: cb'];
        yield 'the first row refused: INSERT INTO t VALUES (1, 1, -1, 1) ON CONFLICT (id) DO UPDATE SET b = 7' => [[], $rows, 'INSERT INTO t VALUES (1, 1, -1, 1) ON CONFLICT (id) DO UPDATE SET b = 7', 'CHECK constraint failed: cb'];
        yield 'the first row refused: INSERT INTO t VALUES (1, 1, 1, 1), (3, 1, -1, 1) ON CONFLICT (id) DO UPDATE SET c = -7' => [[], $rows, 'INSERT INTO t VALUES (1, 1, 1, 1), (3, 1, -1, 1) ON CONFLICT (id) DO UPDATE SET c = -7', 'CHECK constraint failed: cc'];
        yield 'the first row refused: INSERT INTO t VALUES (1, 1, -1, 1) ON CONFLICT DO NOTHING' => [[], $rows, 'INSERT INTO t VALUES (1, 1, -1, 1) ON CONFLICT DO NOTHING', 'CHECK constraint failed: cb'];
        yield 'the first row refused: INSERT OR REPLACE INTO t VALUES (3, 1, 1, -1), (1, 1, -1, 1)' => [[], $rows, 'INSERT OR REPLACE INTO t VALUES (3, 1, 1, -1), (1, 1, -1, 1)', 'CHECK constraint failed: cc'];
        yield 'left out: INSERT OR IGNORE INTO t VALUES (3, 1, -1, 1), (4, NULL, 1, 1), (1, 1, 1, 1), (6, 1, 6, 6)' => [[], $rows, 'INSERT OR IGNORE INTO t VALUES (3, 1, -1, 1), (4, NULL, 1, 1), (1, 1, 1, 1), (6, 1, 6, 6)', ''];
        yield 'left out: INSERT OR IGNORE INTO t SELECT id + 10, a, b - 1, c FROM t' => [[], $rows, 'INSERT OR IGNORE INTO t SELECT id + 10, a, b - 1, c FROM t', ''];
        yield 'left out: UPDATE OR IGNORE t SET b = CASE id WHEN 2 THEN -1 ELSE 9 END' => [[], $rows, 'UPDATE OR IGNORE t SET b = CASE id WHEN 2 THEN -1 ELSE 9 END', ''];
        yield 'left out: UPDATE OR IGNORE t SET id = CASE id WHEN 1 THEN 2 ELSE id + 10 END, c = CASE id WHEN 5 THEN -1 ELSE c END' => [[], $rows, 'UPDATE OR IGNORE t SET id = CASE id WHEN 1 THEN 2 ELSE id + 10 END, c = CASE id WHEN 5 THEN -1 ELSE c END', ''];
        yield 'left out: INSERT OR IGNORE INTO t VALUES (1, 1, -1, 1), (3, 1, 3, 3) ON CONFLICT (id) DO UPDATE SET b = 7' => [[], $rows, 'INSERT OR IGNORE INTO t VALUES (1, 1, -1, 1), (3, 1, 3, 3) ON CONFLICT (id) DO UPDATE SET b = 7', ''];
        yield 'left out: INSERT OR IGNORE INTO t VALUES (1, 1, 1, 1) ON CONFLICT (id) DO UPDATE SET b = -7' => [[], $rows, 'INSERT OR IGNORE INTO t VALUES (1, 1, 1, 1) ON CONFLICT (id) DO UPDATE SET b = -7', 'CHECK constraint failed: cb'];
        yield 'left out: INSERT OR IGNORE INTO t VALUES (1, 1, -1, 1), (3, 1, 3, 3) ON CONFLICT DO NOTHING' => [[], $rows, 'INSERT OR IGNORE INTO t VALUES (1, 1, -1, 1), (3, 1, 3, 3) ON CONFLICT DO NOTHING', ''];
        yield 'declared in the session: INSERT INTO t VALUES (2, 10, 20)' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CONSTRAINT x CHECK (a > 0) CHECK (a < 9) CONSTRAINT z NOT NULL CHECK (a <> 5), b INT CONSTRAINT bb CHECK (b < 100), CHECK ( "b" > a ), CONSTRAINT y UNIQUE (a) CHECK (b > 1), CHECK (b <   200))', 'INSERT INTO t VALUES (1, 1, 50)'], 'INSERT INTO t VALUES (2, 10, 20)', 'CHECK constraint failed: x'];
        yield 'declared in the session: INSERT INTO t VALUES (2, 5, 20)' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CONSTRAINT x CHECK (a > 0) CHECK (a < 9) CONSTRAINT z NOT NULL CHECK (a <> 5), b INT CONSTRAINT bb CHECK (b < 100), CHECK ( "b" > a ), CONSTRAINT y UNIQUE (a) CHECK (b > 1), CHECK (b <   200))', 'INSERT INTO t VALUES (1, 1, 50)'], 'INSERT INTO t VALUES (2, 5, 20)', 'CHECK constraint failed: z'];
        yield 'declared in the session: INSERT INTO t VALUES (2, 2, 1)' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CONSTRAINT x CHECK (a > 0) CHECK (a < 9) CONSTRAINT z NOT NULL CHECK (a <> 5), b INT CONSTRAINT bb CHECK (b < 100), CHECK ( "b" > a ), CONSTRAINT y UNIQUE (a) CHECK (b > 1), CHECK (b <   200))', 'INSERT INTO t VALUES (1, 1, 50)'], 'INSERT INTO t VALUES (2, 2, 1)', 'CHECK constraint failed: bb'];
        yield 'declared in the session: INSERT INTO t VALUES (2, 3, 2)' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CONSTRAINT x CHECK (a > 0) CHECK (a < 9) CONSTRAINT z NOT NULL CHECK (a <> 5), b INT CONSTRAINT bb CHECK (b < 100), CHECK ( "b" > a ), CONSTRAINT y UNIQUE (a) CHECK (b > 1), CHECK (b <   200))', 'INSERT INTO t VALUES (1, 1, 50)'], 'INSERT INTO t VALUES (2, 3, 2)', 'CHECK constraint failed: bb'];
        yield 'declared in the session: INSERT INTO t VALUES (2, 3, 300)' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CONSTRAINT x CHECK (a > 0) CHECK (a < 9) CONSTRAINT z NOT NULL CHECK (a <> 5), b INT CONSTRAINT bb CHECK (b < 100), CHECK ( "b" > a ), CONSTRAINT y UNIQUE (a) CHECK (b > 1), CHECK (b <   200))', 'INSERT INTO t VALUES (1, 1, 50)'], 'INSERT INTO t VALUES (2, 3, 300)', 'CHECK constraint failed: bb'];
        yield 'declared in the session: INSERT INTO t VALUES (2, 3, 150)' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CONSTRAINT x CHECK (a > 0) CHECK (a < 9) CONSTRAINT z NOT NULL CHECK (a <> 5), b INT CONSTRAINT bb CHECK (b < 100), CHECK ( "b" > a ), CONSTRAINT y UNIQUE (a) CHECK (b > 1), CHECK (b <   200))', 'INSERT INTO t VALUES (1, 1, 50)'], 'INSERT INTO t VALUES (2, 3, 150)', 'CHECK constraint failed: bb'];
        yield 'declared in the session: UPDATE t SET a = 0' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CONSTRAINT x CHECK (a > 0) CHECK (a < 9) CONSTRAINT z NOT NULL CHECK (a <> 5), b INT CONSTRAINT bb CHECK (b < 100), CHECK ( "b" > a ), CONSTRAINT y UNIQUE (a) CHECK (b > 1), CHECK (b <   200))', 'INSERT INTO t VALUES (1, 1, 50)'], 'UPDATE t SET a = 0', 'CHECK constraint failed: x'];
        yield 'declared in the session: UPDATE t SET b = NULL' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CONSTRAINT x CHECK (a > 0) CHECK (a < 9) CONSTRAINT z NOT NULL CHECK (a <> 5), b INT CONSTRAINT bb CHECK (b < 100), CHECK ( "b" > a ), CONSTRAINT y UNIQUE (a) CHECK (b > 1), CHECK (b <   200))', 'INSERT INTO t VALUES (1, 1, 50)'], 'UPDATE t SET b = NULL', ''];
        yield 'declared in the session: INSERT INTO t VALUES (1, 1, 50) ON CONFLICT (id) DO UPDATE SET b = 0' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CONSTRAINT x CHECK (a > 0) CHECK (a < 9) CONSTRAINT z NOT NULL CHECK (a <> 5), b INT CONSTRAINT bb CHECK (b < 100), CHECK ( "b" > a ), CONSTRAINT y UNIQUE (a) CHECK (b > 1), CHECK (b <   200))', 'INSERT INTO t VALUES (1, 1, 50)'], 'INSERT INTO t VALUES (1, 1, 50) ON CONFLICT (id) DO UPDATE SET b = 0', 'CHECK constraint failed: bb'];
        yield 'declared in the session: INSERT OR REPLACE INTO t VALUES (1, 0, 50)' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CONSTRAINT x CHECK (a > 0) CHECK (a < 9) CONSTRAINT z NOT NULL CHECK (a <> 5), b INT CONSTRAINT bb CHECK (b < 100), CHECK ( "b" > a ), CONSTRAINT y UNIQUE (a) CHECK (b > 1), CHECK (b <   200))', 'INSERT INTO t VALUES (1, 1, 50)'], 'INSERT OR REPLACE INTO t VALUES (1, 0, 50)', 'CHECK constraint failed: x'];
        yield 'declared in the session: ALTER TABLE t ADD COLUMN c INT DEFAULT 0 CHECK (c > 0)' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CONSTRAINT x CHECK (a > 0) CHECK (a < 9) CONSTRAINT z NOT NULL CHECK (a <> 5), b INT CONSTRAINT bb CHECK (b < 100), CHECK ( "b" > a ), CONSTRAINT y UNIQUE (a) CHECK (b > 1), CHECK (b <   200))', 'INSERT INTO t VALUES (1, 1, 50)'], 'ALTER TABLE t ADD COLUMN c INT DEFAULT 0 CHECK (c > 0)', 'CHECK constraint failed'];
        yield 'declared in the session: ALTER TABLE t ADD COLUMN c INT CHECK (c > 0)' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CONSTRAINT x CHECK (a > 0) CHECK (a < 9) CONSTRAINT z NOT NULL CHECK (a <> 5), b INT CONSTRAINT bb CHECK (b < 100), CHECK ( "b" > a ), CONSTRAINT y UNIQUE (a) CHECK (b > 1), CHECK (b <   200))', 'INSERT INTO t VALUES (1, 1, 50)'], 'ALTER TABLE t ADD COLUMN c INT CHECK (c > 0)', ''];
        yield 'declared in the session: ALTER TABLE t DROP COLUMN b' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CONSTRAINT x CHECK (a > 0) CHECK (a < 9) CONSTRAINT z NOT NULL CHECK (a <> 5), b INT CONSTRAINT bb CHECK (b < 100), CHECK ( "b" > a ), CONSTRAINT y UNIQUE (a) CHECK (b > 1), CHECK (b <   200))', 'INSERT INTO t VALUES (1, 1, 50)'], 'ALTER TABLE t DROP COLUMN b', 'no such column: b'];
        yield 'declared in the session: ALTER TABLE t RENAME COLUMN b TO c' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CONSTRAINT x CHECK (a > 0) CHECK (a < 9) CONSTRAINT z NOT NULL CHECK (a <> 5), b INT CONSTRAINT bb CHECK (b < 100), CHECK ( "b" > a ), CONSTRAINT y UNIQUE (a) CHECK (b > 1), CHECK (b <   200))', 'INSERT INTO t VALUES (1, 1, 50)'], 'ALTER TABLE t RENAME COLUMN b TO c', ''];
        yield 'renamed columns: INSERT INTO t VALUES (2, 1, 500)' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CHECK (a > 0), b INT, CHECK ("b" < 100))', 'INSERT INTO t VALUES (1, 1, 50)', 'ALTER TABLE t RENAME COLUMN b TO c', 'ALTER TABLE t RENAME COLUMN a TO "a b"'], 'INSERT INTO t VALUES (2, 1, 500)', 'CHECK constraint failed: c'];
        yield 'renamed columns: INSERT INTO t VALUES (2, 0, 5)' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CHECK (a > 0), b INT, CHECK ("b" < 100))', 'INSERT INTO t VALUES (1, 1, 50)', 'ALTER TABLE t RENAME COLUMN b TO c', 'ALTER TABLE t RENAME COLUMN a TO "a b"'], 'INSERT INTO t VALUES (2, 0, 5)', 'CHECK constraint failed: a b'];
        yield 'renamed columns: UPDATE t SET c = 100' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, a INT CHECK (a > 0), b INT, CHECK ("b" < 100))', 'INSERT INTO t VALUES (1, 1, 50)', 'ALTER TABLE t RENAME COLUMN b TO c', 'ALTER TABLE t RENAME COLUMN a TO "a b"'], 'UPDATE t SET c = 100', 'CHECK constraint failed: c'];
        yield 'read from the database: INSERT INTO t VALUES (3, -1)' => [['CREATE TABLE t (id INT PRIMARY KEY, qty INT NOT NULL CHECK (qty >= 0))'], [], 'INSERT INTO t VALUES (3, -1)', 'CHECK constraint failed: qty >= 0'];
        yield 'read from the database: INSERT INTO t VALUES (3, 1)' => [['CREATE TABLE t (id INT PRIMARY KEY, qty INT NOT NULL CHECK (qty >= 0))'], [], 'INSERT INTO t VALUES (3, 1)', ''];
        yield 'compared as text: INSERT INTO t VALUES (2, \'x\')' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, q TEXT CHECK (q <> \'x\'))', 'INSERT INTO t VALUES (1, \'a\')'], 'INSERT INTO t VALUES (2, \'x\')', 'CHECK constraint failed: q <> \'x\''];
        yield 'compared as text: INSERT INTO t VALUES (2, 1)' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, q TEXT CHECK (q <> \'x\'))', 'INSERT INTO t VALUES (1, \'a\')'], 'INSERT INTO t VALUES (2, 1)', ''];
        yield 'compared as text: UPDATE t SET q = \'x\'' => [[], ['CREATE TABLE t (id INT PRIMARY KEY, q TEXT CHECK (q <> \'x\'))', 'INSERT INTO t VALUES (1, \'a\')'], 'UPDATE t SET q = \'x\'', 'CHECK constraint failed: q <> \'x\''];
    }

    /**
     * @param list<string> $physical
     * @param list<string> $setup
     */
    #[DataProvider('providerStatements')]
    public function testZtdRefusesWhatSqliteRefuses(array $physical, array $setup, string $sql, string $refusal): void
    {
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
        $native = new PDO('sqlite::memory:', null, null, $options);
        array_map(static fn (string $statement): int|false => $native->exec($statement), [...$physical, ...$setup]);
        $nativeRefusal = Failure::of($native, $sql);
        $expectedRows = PostgreSqlParity::outcome($native, 'SELECT * FROM t');

        $raw = new PDO('sqlite::memory:', null, null, $options);
        array_map(static fn (string $statement): int|false => $raw->exec($statement), $physical);
        $ztd = ZtdPdo::fromPdo($raw);
        array_map(static fn (string $statement): int|false => $ztd->exec($statement), $setup);
        $ztdRefusal = Failure::of($ztd, $sql);
        $actualRows = PostgreSqlParity::outcome($ztd, 'SELECT * FROM t');
        $physicalRows = PostgreSqlParity::outcome($raw, 'SELECT * FROM t');

        self::assertStringContainsString($refusal, $nativeRefusal);
        self::assertStringContainsString($refusal, $ztdRefusal);
        self::assertSame($nativeRefusal === '', $ztdRefusal === '');
        self::assertSame($expectedRows, $actualRows);
        self::assertContains($physicalRows, [['rows', []], ['error', 'failed']]);
    }
}
