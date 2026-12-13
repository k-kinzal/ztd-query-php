<?php

declare(strict_types=1);

namespace Tests\Integration\Sqlite;

use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Adapter\Pdo\ZtdPdo;

#[CoversNothing]
final class StoredValueParityTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function providerWrites(): iterable
    {
        $typed = 'CREATE TABLE t (id INTEGER PRIMARY KEY, i INTEGER, n NUMERIC, r REAL, s TEXT, b BLOB, u, flag BOOLEAN, day DATE, doc JSON)';
        $read = 'SELECT id, i, typeof(i), n, typeof(n), r, typeof(r), s, typeof(s), hex(b), typeof(b), u, typeof(u), flag, typeof(flag), day, typeof(day), doc, typeof(doc) FROM t ORDER BY id';
        yield 'text that is an integer' => [$typed, "INSERT INTO t VALUES (1, '42', '42', '42', '42', '42', '42', '1', '20240101', '{}')", $read];
        yield 'text that is a whole real' => [$typed, "INSERT INTO t VALUES (1, '42.0', '42.0', '42.0', '42.0', '42.0', '42.0', '1.0', '2024.0', '1e2')", $read];
        yield 'text that is a fraction' => [$typed, "INSERT INTO t VALUES (1, '4.5', ' 4.5 ', '4.5', '4.5', '4.5', '4.5', '0.5', '2024-01-01', '[1]')", $read];
        yield 'text that is no number' => [$typed, "INSERT INTO t VALUES (1, 'abc', '0x10', 'abc', 'abc', 'abc', 'abc', 'true', 'today', '{\"a\":1}')", $read];
        yield 'numbers' => [$typed, 'INSERT INTO t VALUES (1, 42.0, 4.5, 1, 42, 42, 4.0, 1, 20240101, 1e20)', $read];
        yield 'bytes' => [$typed, "INSERT INTO t VALUES (1, x'ff34', x'ff34', x'ff34', x'ff34', x'ff34', x'00ff', x'01', x'0a00', x'7b00')", $read];
        yield 'update to text that is a number' => [$typed, "INSERT INTO t (id) VALUES (1); UPDATE t SET i = '7', n = '7.50', r = '7', s = 7, b = '7', u = '7', flag = 'false', day = '1.5e1'", $read];
        yield 'update to bytes' => [$typed, "INSERT INTO t (id, s) VALUES (1, 'x'); UPDATE t SET s = x'00', b = x'00', i = x'ff'", $read];
        yield 'update from a column' => [$typed, "INSERT INTO t (id, s, u) VALUES (1, '12', '13'); UPDATE t SET i = s, r = u, s = i", $read];
        yield 'insert from a query' => [$typed, "INSERT INTO t (id, i, r, s) SELECT 1, '42', '42', 42", $read];
        yield 'upsert' => [$typed, "INSERT INTO t (id, i) VALUES (1, 1); INSERT INTO t (id, i) VALUES (1, 2) ON CONFLICT (id) DO UPDATE SET i = '9', s = 9", $read];
        yield 'replace' => [$typed, "INSERT INTO t (id, i) VALUES (1, 1); INSERT OR REPLACE INTO t (id, i, s) VALUES (1, '3.0', 3.0)", $read];
        yield 'reading text that is a number' => [$typed, "INSERT INTO t (id, i, s) VALUES (1, '42', 42), (2, '42.5', 42.5)", "SELECT id FROM t WHERE i = '42' OR i = '42.5' OR s = 42 ORDER BY id"];
        yield 'rowid alias given text' => ['CREATE TABLE t (id INTEGER PRIMARY KEY, v)', "INSERT INTO t VALUES ('5', 'a'), (' 6 ', 'b'), (7.0, 'c')", 'SELECT id, typeof(id), v FROM t ORDER BY id'];
        yield 'rowid alias given null' => ['CREATE TABLE t (id INTEGER PRIMARY KEY, v)', "INSERT INTO t VALUES (3, 'a'); INSERT INTO t VALUES (NULL, 'b'); INSERT INTO t (id, v) SELECT NULL, 'c'", 'SELECT id, v FROM t ORDER BY id'];
        yield 'text primary key given null' => ['CREATE TABLE t (k TEXT PRIMARY KEY, v)', "INSERT INTO t VALUES (NULL, 'a'), (NULL, 'b')", 'SELECT k, v FROM t ORDER BY v'];
        yield 'composite primary key given null' => ['CREATE TABLE t (a INT, b INT, v, PRIMARY KEY (a, b))', "INSERT INTO t VALUES (1, NULL, 'a'), (1, NULL, 'b'), (NULL, NULL, 'c')", 'SELECT a, b, v FROM t ORDER BY v'];
        yield 'strict table' => ['CREATE TABLE t (id INTEGER PRIMARY KEY, i INT, r REAL, s TEXT, b BLOB, a ANY) STRICT', "INSERT INTO t VALUES (1, '42', 4, 'x', x'00', '000123'); UPDATE t SET i = 7.0, r = '2.5', a = 7.0", 'SELECT i, typeof(i), r, typeof(r), s, hex(b), a, typeof(a) FROM t'];
        yield 'rowids given NULL among given rowids' => ['CREATE TABLE t (id INTEGER PRIMARY KEY, v)', "INSERT INTO t VALUES (10, 'x'); INSERT INTO t VALUES (NULL, 'a'), (20, 'b'), (NULL, 'c'), (5, 'd'), ('30', 'e'), (NULL, 'f')", 'SELECT id, typeof(id), v FROM t ORDER BY id'];
        yield 'rowids selected as NULL among selected rowids' => ['CREATE TABLE t (id INTEGER PRIMARY KEY, v)', "INSERT INTO t VALUES (3, 'x'); INSERT INTO t (id, v) SELECT * FROM (VALUES (NULL, 'a'), (20, 'b'), (NULL, 'c'))", 'SELECT id, v FROM t ORDER BY id'];
        yield 'rows sharing a NULL key updated and deleted one by one' => ['CREATE TABLE t (k TEXT PRIMARY KEY, v)', "INSERT INTO t VALUES (NULL, 'a'), (NULL, 'b'), (NULL, 'b'), ('x', 'c'); UPDATE t SET v = 'z' WHERE v = 'b'; DELETE FROM t WHERE v = 'a'; UPDATE t SET k = 'y' WHERE v = 'c'", 'SELECT k, v FROM t ORDER BY k, v'];
        yield 'rows sharing a NULL in a composite key' => ['CREATE TABLE t (a INT, b INT, v, PRIMARY KEY (a, b))', "INSERT INTO t VALUES (1, NULL, 'a'), (1, NULL, 'b'); UPDATE t SET a = NULL WHERE v = 'b'; DELETE FROM t WHERE a = 1", 'SELECT a, b, v FROM t ORDER BY v'];
        yield 'identical rows of a table without a key' => ['CREATE TABLE t (a, v, g AS (a * 2))', "INSERT INTO t (a, v) VALUES (1, 'a'), (1, 'a'), (2, 'b'); UPDATE t SET v = 'z' WHERE a = 1; DELETE FROM t WHERE a = 2", 'SELECT a, v, g FROM t ORDER BY a, v'];
        yield 'generated columns of a strict table' => ['CREATE TABLE t (id INTEGER PRIMARY KEY, a TEXT, g INT AS (a || \'0\'), h INT AS (a * 2) STORED) STRICT', "INSERT INTO t (id, a) VALUES (1, '1'); UPDATE t SET a = '2'; INSERT INTO t (id, a) VALUES (1, '5') ON CONFLICT (id) DO UPDATE SET a = '3'", 'SELECT a, g, typeof(g), h, typeof(h) FROM t'];
        yield 'column added to a strict table' => ['CREATE TABLE t (a INT) STRICT', "ALTER TABLE t ADD COLUMN b INT; ALTER TABLE t ADD COLUMN c ANY; INSERT INTO t VALUES (1, '7', '007')", 'SELECT a, b, typeof(b), c, typeof(c) FROM t'];
        yield 'columns added to a populated strict table' => ['CREATE TABLE t (a INT) STRICT', "INSERT INTO t VALUES (1), (2); ALTER TABLE t ADD COLUMN b INT DEFAULT '7'; ALTER TABLE t ADD COLUMN c INT AS (a * 2); ALTER TABLE t ADD COLUMN d INT NOT NULL DEFAULT 3; INSERT INTO t (a, b) VALUES (5, '8')", 'SELECT a, b, typeof(b), c, typeof(c), d FROM t ORDER BY a'];
        yield 'generated columns' => ['CREATE TABLE t (a INTEGER, g INTEGER GENERATED ALWAYS AS (a || \'0\'), h TEXT AS (a * 2) STORED)', 'INSERT INTO t (a) VALUES (4)', 'SELECT a, g, typeof(g), h, typeof(h) FROM t'];
    }

    #[DataProvider('providerWrites')]
    public function testWritesStoreWhatSqliteStores(string $schema, string $writes, string $read): void
    {
        $native = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_STRINGIFY_FETCHES => false]);
        $native->exec($schema);
        $native->exec($writes);
        $raw = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_STRINGIFY_FETCHES => false]);
        $raw->exec($schema);
        $ztd = ZtdPdo::fromPdo($raw);
        $ztd->exec($writes);
        $expected = $native->query($read);
        $actual = $ztd->query($read);
        self::assertNotFalse($expected);
        self::assertNotFalse($actual);

        self::assertSame(var_export($expected->fetchAll(PDO::FETCH_NUM), true), var_export($actual->fetchAll(PDO::FETCH_NUM), true));
    }

    public function testBoundTextIsStoredByTheColumnsAffinity(): void
    {
        $schema = 'CREATE TABLE t (id INTEGER PRIMARY KEY, i INTEGER, r REAL, s TEXT, b BLOB)';
        $native = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_STRINGIFY_FETCHES => false]);
        $native->exec($schema);
        $native->prepare('INSERT INTO t VALUES (?, ?, ?, ?, ?)')->execute(['1', '42', '42', '42', '42']);
        $raw = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_STRINGIFY_FETCHES => false]);
        $raw->exec($schema);
        $ztd = ZtdPdo::fromPdo($raw);
        $insert = $ztd->prepare('INSERT INTO t VALUES (?, ?, ?, ?, ?)');
        self::assertNotFalse($insert);
        $insert->execute(['1', '42', '42', '42', '42']);
        $read = 'SELECT id, typeof(id), i, typeof(i), r, typeof(r), s, typeof(s), b, typeof(b) FROM t';
        $expected = $native->query($read);
        $actual = $ztd->query($read);
        self::assertNotFalse($expected);
        self::assertNotFalse($actual);

        self::assertSame(var_export($expected->fetchAll(PDO::FETCH_NUM), true), var_export($actual->fetchAll(PDO::FETCH_NUM), true));
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function providerRefusedWrites(): iterable
    {
        $strict = 'CREATE TABLE readings (id INTEGER PRIMARY KEY, value INTEGER NOT NULL) STRICT';
        yield 'strict text into INTEGER' => [$strict, "INSERT INTO readings VALUES (1, 'high')", 'cannot store TEXT value in INTEGER column readings.value', 'cannot store TEXT value in INTEGER column readings.value'];
        yield 'strict real into INTEGER' => [$strict, 'INSERT INTO readings VALUES (1, 4.5)', 'cannot store REAL value in INTEGER column readings.value', 'cannot store REAL value in INTEGER column readings.value'];
        yield 'strict update' => [$strict, "INSERT INTO readings VALUES (1, 1); UPDATE readings SET value = x'00'", 'cannot store BLOB value in INTEGER column readings.value', 'cannot store BLOB value in INTEGER column readings.value'];
        yield 'rowid alias given text' => ['CREATE TABLE t (id INTEGER PRIMARY KEY, v)', "INSERT INTO t VALUES ('one', 'a')", 'datatype mismatch', 'datatype mismatch'];
        yield 'WITHOUT ROWID key given null' => ['CREATE TABLE t (k TEXT PRIMARY KEY, v) WITHOUT ROWID', "INSERT INTO t VALUES (NULL, 'a')", 'NOT NULL constraint failed: t.k', 'NOT NULL constraint failed: t.k'];
        yield 'STRICT key given null' => ['CREATE TABLE t (k TEXT PRIMARY KEY, v ANY) STRICT', "INSERT INTO t VALUES (NULL, 'a')", 'NOT NULL constraint failed: t.k', 'NOT NULL constraint failed: t.k'];
        yield 'rowid alias updated to null' => ['CREATE TABLE t (id INTEGER PRIMARY KEY, v)', "INSERT INTO t VALUES (1, 'a'); UPDATE t SET id = NULL", 'datatype mismatch', 'datatype mismatch'];
        yield 'column added to a strict table given text' => ['CREATE TABLE t (a INT) STRICT', "ALTER TABLE t ADD COLUMN b INT; INSERT INTO t VALUES (1, 'x')", 'cannot store TEXT value in INT column t.b', 'cannot store TEXT value in INT column t.b'];
        yield 'default a populated strict table refuses' => ['CREATE TABLE t (a INT) STRICT', "INSERT INTO t VALUES (1); ALTER TABLE t ADD COLUMN b INT DEFAULT 'x'", 'type mismatch on DEFAULT', 'type mismatch on DEFAULT'];
        yield 'NOT NULL column without default added to a populated strict table' => ['CREATE TABLE t (a INT) STRICT', 'INSERT INTO t VALUES (1); ALTER TABLE t ADD COLUMN b INT NOT NULL', 'Cannot add a NOT NULL column with default value NULL', 'Cannot add a NOT NULL column with default value NULL'];
        yield 'STORED column added to a populated strict table' => ['CREATE TABLE t (a INT) STRICT', 'INSERT INTO t VALUES (1); ALTER TABLE t ADD COLUMN b INT AS (a * 2) STORED', 'cannot add a STORED column', 'cannot add a STORED column'];
        yield 'UNIQUE column added to a strict table' => ['CREATE TABLE t (a INT) STRICT', 'ALTER TABLE t ADD COLUMN b INT UNIQUE', 'Cannot add a UNIQUE column', 'Cannot add a UNIQUE column'];
        yield 'rowid alias given a fraction' => ['CREATE TABLE t (id INTEGER PRIMARY KEY, v)', "INSERT INTO t VALUES (1.5, 'a')", 'datatype mismatch', 'datatype mismatch'];
    }

    #[DataProvider('providerRefusedWrites')]
    public function testWritesSqliteRefusesAreRefused(string $schema, string $writes, string $nativeMessage, string $ztdMessage): void
    {
        $native = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $native->exec($schema);
        $raw = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $raw->exec($schema);
        $ztd = ZtdPdo::fromPdo($raw);
        $nativeError = '';
        $ztdError = '';
        try {
            $native->exec($writes);
        } catch (PDOException $exception) {
            $nativeError = $exception->getMessage();
        }
        try {
            $ztd->exec($writes);
        } catch (PDOException $exception) {
            $ztdError = $exception->getMessage();
        }

        self::assertStringContainsString($nativeMessage, $nativeError);
        self::assertStringContainsString($ztdMessage, $ztdError);
        self::assertSame($nativeError, $ztdError);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function providerWritesSqliteRefusesByRelease(): iterable
    {
        yield 'generated value a strict column refuses' => ['CREATE TABLE t (a TEXT, g INT AS (a || \'x\')) STRICT', "INSERT INTO t (a) VALUES ('1')", 'SELECT a, g, typeof(g) FROM t'];
        yield 'update leaving a generated value a strict column refuses' => ['CREATE TABLE t (a TEXT, g INT AS (a || \'0\')) STRICT', "INSERT INTO t (a) VALUES ('1'); UPDATE t SET a = 'x'", 'SELECT a, g, typeof(g) FROM t'];
        yield 'upsert leaving a generated value a strict column refuses' => ['CREATE TABLE t (id INTEGER PRIMARY KEY, a TEXT, g INT AS (a || \'0\')) STRICT', "INSERT INTO t (id, a) VALUES (1, '1'); INSERT INTO t (id, a) VALUES (1, '2') ON CONFLICT (id) DO UPDATE SET a = 'y'", 'SELECT id, a, g, typeof(g) FROM t'];
        yield 'generated value a populated strict table refuses' => ['CREATE TABLE t (a INT) STRICT', "INSERT INTO t VALUES (1); ALTER TABLE t ADD COLUMN b INT AS (a || 'x')", 'SELECT * FROM t'];
    }

    #[DataProvider('providerWritesSqliteRefusesByRelease')]
    public function testWritesSqliteRefusesByReleaseAreRefusedWhenTheLinkedSqliteRefusesThem(string $schema, string $writes, string $read): void
    {
        $native = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_STRINGIFY_FETCHES => false]);
        $native->exec($schema);
        $raw = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_STRINGIFY_FETCHES => false]);
        $raw->exec($schema);
        $ztd = ZtdPdo::fromPdo($raw);
        $nativeError = 'stored';
        $ztdError = 'stored';
        try {
            $native->exec($writes);
        } catch (PDOException $exception) {
            $nativeError = $exception->errorInfo[2] ?? null;
        }
        try {
            $ztd->exec($writes);
        } catch (PDOException $exception) {
            $ztdError = $exception->getMessage();
        }
        $expected = $native->query($read);
        $actual = $ztd->query($read);
        self::assertNotFalse($expected);
        self::assertNotFalse($actual);

        self::assertIsString($nativeError);
        self::assertStringContainsString($nativeError, $ztdError);
        self::assertSame($nativeError === 'stored', $ztdError === 'stored');
        self::assertSame(var_export($expected->fetchAll(PDO::FETCH_NUM), true), var_export($actual->fetchAll(PDO::FETCH_NUM), true));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function providerReturnedGeneratedValues(): iterable
    {
        $strict = "CREATE TABLE t (id INTEGER PRIMARY KEY, a TEXT, g3 INT AS (g2 + 1), g2 INT AS (g1 * 2) STORED, g1 TEXT AS (a || '0'), r REAL AS (a)) STRICT";
        $loose = "CREATE TABLE t (id INTEGER PRIMARY KEY, a, g INTEGER AS (a || '0'), h TEXT AS (a * 2) STORED)";
        yield 'INSERT into a strict table' => [$strict, 'SELECT 1', "INSERT INTO t (id, a) VALUES (1, '1'), (2, NULL) RETURNING id, g3, g2, g1, r"];
        yield 'UPDATE of a strict table' => [$strict, "INSERT INTO t (id, a) VALUES (1, '1')", "UPDATE t SET a = '2' RETURNING id, g3, g2, g1, r"];
        yield 'INSERT into a table that is not strict' => [$loose, 'SELECT 1', "INSERT INTO t (id, a) VALUES (1, 4), (2, 'x') RETURNING id, g, h"];
        yield 'UPDATE of a table that is not strict' => [$loose, 'INSERT INTO t (id, a) VALUES (1, 4)', 'UPDATE t SET a = 5 RETURNING id, g, h'];
    }

    #[DataProvider('providerReturnedGeneratedValues')]
    public function testReturningGivesTheGeneratedValuesSqliteStores(string $schema, string $setup, string $returning): void
    {
        $native = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_STRINGIFY_FETCHES => false]);
        $native->exec($schema);
        $native->exec($setup);
        $raw = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_STRINGIFY_FETCHES => false]);
        $raw->exec($schema);
        $ztd = ZtdPdo::fromPdo($raw);
        $ztd->exec($setup);
        $expected = $native->query($returning);
        $actual = $ztd->query($returning);
        self::assertNotFalse($expected);
        self::assertNotFalse($actual);

        self::assertSame(var_export($expected->fetchAll(PDO::FETCH_NUM), true), var_export($actual->fetchAll(PDO::FETCH_NUM), true));
    }
}
