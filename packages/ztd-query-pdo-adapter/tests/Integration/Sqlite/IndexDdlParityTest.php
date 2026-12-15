<?php

declare(strict_types=1);

namespace Tests\Integration\Sqlite;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use Tests\Fake\PostgreSqlParity;
use Tests\Fake\SqliteSession;
use ZtdQuery\Adapter\Pdo\ZtdPdo;
use ZtdQuery\Adapter\Pdo\ZtdPdoException;
use ZtdQuery\Exception\UnsupportedSqlException;

/**
 * @requires extension pdo_sqlite
 */
#[CoversNothing]
#[Large]
final class IndexDdlParityTest extends TestCase
{
    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function providerSessions(): iterable
    {
        $t = 'CREATE TABLE t (id INTEGER PRIMARY KEY, u INT, v TEXT)';
        yield '#1652 ON CONFLICT naming a column no key covers' => [[$t, "INSERT INTO t VALUES (1, 10, 'a')", "INSERT INTO t VALUES (2, 10, 'b') ON CONFLICT (u) DO UPDATE SET v = excluded.v", 'SELECT * FROM t']];
        yield 'ON CONFLICT naming the column of an index that is not unique' => [[$t, 'CREATE INDEX i ON t (u)', "INSERT INTO t VALUES (2, 10, 'b') ON CONFLICT (u) DO NOTHING", 'SELECT * FROM t']];
        yield 'a unique index refuses a repeated value' => [[$t, 'CREATE UNIQUE INDEX i ON t (u)', "INSERT INTO t VALUES (1, 10, 'a')", "INSERT INTO t VALUES (2, 10, 'b')", 'SELECT * FROM t']];
        yield 'ON CONFLICT on a unique index' => [[$t, 'CREATE UNIQUE INDEX i ON t (u)', "INSERT INTO t VALUES (1, 10, 'a')", "INSERT INTO t VALUES (2, 10, 'b') ON CONFLICT (u) DO UPDATE SET v = excluded.v", 'SELECT * FROM t']];
        yield 'ON CONFLICT names the columns of a unique index in any order and case' => [['CREATE TABLE t (id INTEGER PRIMARY KEY, u INT, w INT, v TEXT)', 'CREATE UNIQUE INDEX i ON t (u, w)', "INSERT INTO t VALUES (1, 1, 2, 'a')", "INSERT INTO t VALUES (2, 1, 2, 'b') ON CONFLICT (W, u) DO UPDATE SET v = excluded.v", 'SELECT * FROM t']];
        yield 'ON CONFLICT naming some of the columns of a unique index' => [['CREATE TABLE t (id INTEGER PRIMARY KEY, u INT, w INT, v TEXT)', 'CREATE UNIQUE INDEX i ON t (u, w)', "INSERT INTO t VALUES (2, 1, 2, 'b') ON CONFLICT (u) DO NOTHING", 'SELECT * FROM t']];
        yield 'ON CONFLICT naming a column twice' => [[$t, 'CREATE UNIQUE INDEX i ON t (u)', "INSERT INTO t VALUES (3, 1, 'b') ON CONFLICT (u, u) DO NOTHING", 'SELECT * FROM t']];
        yield 'ON CONFLICT with DESC and with WHERE on a unique index' => [[$t, 'CREATE UNIQUE INDEX i ON t (u)', "INSERT INTO t VALUES (1, 1, 'a')", "INSERT INTO t VALUES (3, 1, 'b') ON CONFLICT (u DESC) DO NOTHING", "INSERT INTO t VALUES (4, 1, 'c') ON CONFLICT (u) WHERE u > 0 DO NOTHING", 'SELECT * FROM t']];
        yield 'REPLACE through a unique index' => [[$t, 'CREATE UNIQUE INDEX i ON t (u)', "INSERT INTO t VALUES (1, 10, 'a')", "REPLACE INTO t VALUES (2, 10, 'b')", 'SELECT * FROM t']];
        yield 'INSERT OR IGNORE through a unique index' => [[$t, 'CREATE UNIQUE INDEX i ON t (u)', "INSERT INTO t VALUES (1, 10, 'a')", "INSERT OR IGNORE INTO t VALUES (2, 10, 'b')", 'SELECT * FROM t']];
        yield 'UPDATE through a unique index' => [[$t, 'CREATE UNIQUE INDEX i ON t (u)', "INSERT INTO t VALUES (1, 10, 'a'), (2, 20, 'b')", 'UPDATE t SET u = 10 WHERE id = 2', 'UPDATE OR IGNORE t SET u = 10 WHERE id = 2', 'SELECT * FROM t', 'UPDATE OR REPLACE t SET u = 10 WHERE id = 2', 'SELECT * FROM t']];
        yield 'a unique index over two columns' => [[$t, "INSERT INTO t VALUES (1, 10, 'a'), (2, 10, 'b')", 'CREATE UNIQUE INDEX i ON t (u, v)', "INSERT INTO t VALUES (3, 10, 'a')", 'SELECT * FROM t']];
        yield 'a unique index naming a column twice' => [[$t, 'CREATE UNIQUE INDEX i ON t (u, u)', "INSERT INTO t VALUES (1, 10, 'a'), (2, 10, 'b')", 'SELECT * FROM t']];
        yield 'a unique index over the primary key' => [[$t, 'CREATE UNIQUE INDEX i ON t (id)', "INSERT INTO t VALUES (1, 10, 'a')", "INSERT OR IGNORE INTO t VALUES (1, 11, 'b')", 'SELECT * FROM t']];
        yield 'a unique index over DESC' => [[$t, 'CREATE UNIQUE INDEX i ON t (u DESC)', "INSERT INTO t VALUES (1, 10, 'a'), (2, 10, 'b')", 'SELECT * FROM t']];
        yield 'two unique indexes over one column' => [[$t, 'CREATE UNIQUE INDEX i ON t (u)', 'CREATE UNIQUE INDEX j ON t (u)', "INSERT INTO t VALUES (1, 10, 'a')", "INSERT INTO t VALUES (2, 10, 'b') ON CONFLICT (u) DO NOTHING", 'SELECT * FROM t']];
        yield 'a unique index named as a UNIQUE constraint' => [['CREATE TABLE t (id INTEGER PRIMARY KEY, u INT, v TEXT, CONSTRAINT k UNIQUE (u))', 'CREATE UNIQUE INDEX k ON t (v)', "INSERT INTO t VALUES (1, 10, 'a')", "INSERT INTO t VALUES (2, 20, 'a')", "INSERT INTO t VALUES (3, 10, 'b')", "INSERT INTO t VALUES (4, 30, 'a') ON CONFLICT (v) DO UPDATE SET u = excluded.u", 'SELECT * FROM t']];
        yield 'a unique index on rows that already repeat' => [[$t, "INSERT INTO t VALUES (1, 10, 'a'), (2, 10, 'b')", 'CREATE UNIQUE INDEX i ON t (u)', "INSERT INTO t VALUES (3, 10, 'c')", 'SELECT * FROM t']];
        yield 'a unique index on rows that repeat only in NULL' => [[$t, "INSERT INTO t VALUES (1, NULL, 'a'), (2, NULL, 'b')", 'CREATE UNIQUE INDEX i ON t (u)', "INSERT INTO t VALUES (3, NULL, 'c')", "INSERT INTO t VALUES (4, 1, 'c')", "INSERT INTO t VALUES (5, 1, 'c')", 'SELECT * FROM t']];
        yield 'a unique index on a STRICT table' => [['CREATE TABLE s (a INT) STRICT', 'CREATE UNIQUE INDEX i ON s (a)', 'INSERT INTO s VALUES (1)', 'INSERT INTO s VALUES (1)', 'SELECT * FROM s']];
        yield 'a unique index on a WITHOUT ROWID table' => [['CREATE TABLE w (a INT PRIMARY KEY, b) WITHOUT ROWID', 'CREATE UNIQUE INDEX i ON w (b)', 'INSERT INTO w VALUES (1, 1)', 'INSERT INTO w VALUES (2, 1)', 'SELECT * FROM w']];
        yield 'a unique index on a generated column' => [['CREATE TABLE g (a INT, b INT AS (a * 2))', 'CREATE UNIQUE INDEX i ON g (b)', 'INSERT INTO g (a) VALUES (1)', 'INSERT INTO g (a) VALUES (1)', 'SELECT * FROM g']];
        yield 'the name of an index that exists' => [[$t, 'CREATE INDEX i ON t (u)', 'CREATE INDEX i ON t (v)', 'CREATE INDEX IF NOT EXISTS i ON t (v)', 'CREATE INDEX IF NOT EXISTS i ON t (missing)']];
        yield 'the name of a table' => [[$t, 'CREATE INDEX t ON t (u)', 'CREATE INDEX IF NOT EXISTS T ON t (u)']];
        yield 'a table or a rename to the name of an index' => [[$t, 'CREATE INDEX i ON t (u)', 'CREATE TABLE i (a)', 'CREATE TABLE IF NOT EXISTS I (a)', 'CREATE TABLE s (a)', 'ALTER TABLE s RENAME TO I']];
        yield 'a name SQLite reserves' => [[$t, 'CREATE INDEX sqlite_x ON t (u)']];
        yield 'a table that does not exist' => [['CREATE INDEX i ON missing (u)', 'CREATE INDEX IF NOT EXISTS i ON missing (u)']];
        yield 'a column that does not exist' => [[$t, 'CREATE INDEX i ON t (missing)', 'CREATE INDEX i ON t (rowid)']];
        yield 'a virtual table' => [['CREATE VIRTUAL TABLE f USING fts5(a)', 'CREATE INDEX i ON f (a)']];
        yield 'DROP INDEX' => [[$t, 'CREATE INDEX i ON t (u)', 'DROP INDEX i', 'DROP INDEX i', 'DROP INDEX IF EXISTS i', 'DROP INDEX t']];
        yield 'DROP INDEX of a unique index lets values repeat' => [[$t, 'CREATE UNIQUE INDEX i ON t (u)', 'DROP INDEX I', "INSERT INTO t VALUES (1, 10, 'a'), (2, 10, 'b')", 'SELECT * FROM t']];
        yield 'DROP TABLE drops its indexes' => [[$t, 'CREATE INDEX i ON t (u)', 'DROP TABLE t', $t, 'CREATE INDEX i ON t (u)']];
        yield 'RENAME COLUMN renames it in the index' => [[$t, 'CREATE UNIQUE INDEX i ON t (u)', 'ALTER TABLE t RENAME COLUMN u TO w', "INSERT INTO t VALUES (1, 10, 'a')", "INSERT INTO t VALUES (2, 10, 'b')", "INSERT INTO t VALUES (3, 10, 'b') ON CONFLICT (w) DO NOTHING", 'SELECT * FROM t']];
        yield 'DROP COLUMN of an indexed column' => [[$t, 'CREATE INDEX i ON t (u)', 'ALTER TABLE t DROP COLUMN u', 'ALTER TABLE t DROP COLUMN v', 'SELECT * FROM t']];
        yield 'ADD COLUMN keeps the index' => [[$t, 'CREATE UNIQUE INDEX i ON t (u)', 'ALTER TABLE t ADD COLUMN x INT', "INSERT INTO t VALUES (1, 10, 'a', 1)", "INSERT INTO t VALUES (2, 10, 'b', 2)", 'SELECT * FROM t']];
        yield 'RENAME TO keeps the index' => [[$t, 'CREATE UNIQUE INDEX i ON t (u)', 'ALTER TABLE t RENAME TO t2', "INSERT INTO t2 VALUES (1, 10, 'a')", "INSERT INTO t2 VALUES (2, 10, 'b')", 'CREATE INDEX i ON t2 (v)', 'SELECT * FROM t2']];
        yield 'ROLLBACK undoes CREATE INDEX' => [[$t, 'BEGIN', 'CREATE UNIQUE INDEX i ON t (u)', 'ROLLBACK', "INSERT INTO t VALUES (1, 10, 'a'), (2, 10, 'b')", 'SELECT * FROM t']];
        yield 'ROLLBACK TO undoes DROP INDEX' => [[$t, 'BEGIN', 'CREATE UNIQUE INDEX i ON t (u)', 'SAVEPOINT s', 'DROP INDEX i', 'ROLLBACK TO s', 'COMMIT', "INSERT INTO t VALUES (1, 10, 'a'), (2, 10, 'b')", 'SELECT * FROM t']];
        yield 'INDEXED BY' => [[$t, 'CREATE INDEX i ON t (u)', "INSERT INTO t VALUES (1, 10, 'a')", 'SELECT * FROM t INDEXED BY i WHERE u = 10', 'SELECT * FROM t INDEXED BY missing', 'SELECT * FROM t NOT INDEXED', 'UPDATE t INDEXED BY missing SET v = 1', 'DELETE FROM t INDEXED BY i WHERE u = 10', 'SELECT * FROM t']];
        yield 'INDEXED BY an index of another table' => [[$t, 'CREATE TABLE s (b)', 'CREATE INDEX si ON s (b)', 'SELECT * FROM t INDEXED BY si']];
    }

    /**
     * @param list<string> $statements
     */
    #[DataProvider('providerSessions')]
    public function testZtdAgreesWithSqlite(array $statements): void
    {
        $raw = SqliteSession::connect();

        self::assertSame(SqliteSession::replay(SqliteSession::connect(), $statements), SqliteSession::replay(ZtdPdo::fromPdo($raw), $statements));
        self::assertSame([], PostgreSqlParity::rows($raw, 'SELECT type, name FROM sqlite_schema'));
    }

    /**
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function providerReflectedSessions(): iterable
    {
        $t = 'CREATE TABLE t (id INTEGER PRIMARY KEY, u INT, v TEXT)';
        yield 'a unique index the database holds' => [[$t, 'CREATE UNIQUE INDEX i ON t (u)'], ["INSERT INTO t VALUES (1, 10, 'a')", "INSERT INTO t VALUES (2, 10, 'b') ON CONFLICT (u) DO UPDATE SET v = excluded.v", 'SELECT * FROM t', "INSERT INTO t VALUES (3, 10, 'c')", 'CREATE INDEX i ON t (v)', 'DROP INDEX i', "INSERT INTO t VALUES (3, 10, 'c')", 'SELECT * FROM t']];
        yield 'an index the database holds that is not unique' => [[$t, 'CREATE INDEX i ON t (u)'], ["INSERT INTO t VALUES (2, 10, 'b') ON CONFLICT (u) DO NOTHING", 'SELECT * FROM t INDEXED BY i']];
        yield 'an index over an expression the database holds that is not unique' => [[$t, 'CREATE INDEX i ON t (lower(v))'], ["INSERT INTO t VALUES (1, 10, 'a')", 'SELECT * FROM t']];
        yield 'a view the database holds' => [[$t, 'CREATE VIEW v AS SELECT * FROM t'], ['CREATE INDEX i ON v (u)', 'CREATE INDEX v ON t (u)', 'CREATE INDEX IF NOT EXISTS V ON t (u)', 'CREATE INDEX i ON t (u)', 'CREATE INDEX i ON v (u)', 'CREATE TABLE i (a)']];
        yield 'the index SQLite makes for a UNIQUE constraint' => [['CREATE TABLE t (id INTEGER PRIMARY KEY, u INT UNIQUE, v TEXT)'], ['DROP INDEX sqlite_autoindex_t_1', "INSERT INTO t VALUES (2, 10, 'b') ON CONFLICT (u) DO NOTHING", 'SELECT * FROM t']];
    }

    /**
     * @param list<string> $schema
     * @param list<string> $statements
     */
    #[DataProvider('providerReflectedSessions')]
    public function testZtdAgreesWithSqliteOnTheIndexesTheDatabaseHolds(array $schema, array $statements): void
    {
        $native = SqliteSession::connect();
        SqliteSession::run($native, $schema);
        $raw = SqliteSession::connect();
        SqliteSession::run($raw, $schema);

        self::assertSame(SqliteSession::replay($native, $statements), SqliteSession::replay(ZtdPdo::fromPdo($raw), $statements));
        self::assertSame([], PostgreSqlParity::rows($raw, 'SELECT * FROM t'));
    }

    /**
     * @return iterable<string, array{list<string>, list<string>, string}>
     */
    public static function providerNotSimulated(): iterable
    {
        $t = ['CREATE TABLE t (id INTEGER PRIMARY KEY, u INT, v TEXT)'];
        yield 'an index over an expression' => [$t, [], 'CREATE INDEX i ON t (lower(v))'];
        yield 'an index with COLLATE' => [$t, [], 'CREATE UNIQUE INDEX i ON t (v COLLATE NOCASE)'];
        yield 'a partial index' => [$t, [], 'CREATE UNIQUE INDEX i ON t (u) WHERE v IS NOT NULL'];
        yield 'a schema-qualified index name' => [$t, [], 'CREATE INDEX main.i ON t (u)'];
        yield 'DROP INDEX with a schema-qualified name' => [$t, ['CREATE INDEX i ON t (u)'], 'DROP INDEX main.i'];
        yield 'ON CONFLICT with COLLATE' => [$t, ['CREATE UNIQUE INDEX i ON t (v)'], "INSERT INTO t VALUES (3, 1, 'b') ON CONFLICT (v COLLATE NOCASE) DO NOTHING"];
        yield 'a write to a table with a unique index over an expression the database holds' => [[...$t, 'CREATE UNIQUE INDEX i ON t (lower(v))'], [], "INSERT INTO t VALUES (1, 10, 'a')"];
        yield 'an UPDATE of a table with a partial unique index the database holds' => [[...$t, 'CREATE UNIQUE INDEX i ON t (u) WHERE u > 0'], [], 'UPDATE t SET u = 1'];
    }

    /**
     * @param list<string> $schema Statements run on the database before ZTD opens it
     * @param list<string> $session Statements run through ZTD before the statement
     */
    #[DataProvider('providerNotSimulated')]
    public function testZtdRefusesWhatItCannotModelAsNotSimulated(array $schema, array $session, string $sql): void
    {
        $raw = SqliteSession::connect();
        SqliteSession::run($raw, $schema);
        $ztd = ZtdPdo::fromPdo($raw);
        SqliteSession::run($ztd, $session);

        try {
            $ztd->exec($sql);
            self::fail('ZTD ran a statement it cannot model.');
        } catch (ZtdPdoException $failure) {
            $refusal = $failure->getPrevious()?->getPrevious();
            self::assertInstanceOf(UnsupportedSqlException::class, $refusal, $failure->getMessage());
            self::assertTrue($refusal->isNotSimulated());
        }
    }
}
